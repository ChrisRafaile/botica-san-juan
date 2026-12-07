<?php

namespace App\Console\Commands;

use App\Models\Compra;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\InventarioService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Migra a este sistema el catálogo, los proveedores y el stock por lote de
 * SYSVGES (base SQL Server `sysvfarm` de la PC de la botica).
 *
 *     pwsh scripts/extraer-sysvfarm.ps1                       # en la laptop: genera los CSV
 *     php artisan legado:importar-sysvfarm <carpeta>          # simula y deja un informe
 *     php artisan legado:importar-sysvfarm <carpeta> --aplicar --crear-productos --cargar-stock --usuario=1
 *
 * QUÉ SE MIGRA Y CÓMO
 *
 *  - Proveedores (`provee`): se emparejan por RUC y, si no tienen, por nombre
 *    exacto normalizado. Los que no existen se crean.
 *  - Productos (`articulo`): se emparejan por la tabla de correspondencias
 *    (ejecuciones anteriores), por código de barras o por nombre exacto
 *    normalizado, y solo si hay UN candidato. Igual que el importador del
 *    padrón, no se empareja por parecido: unir dos fichas de medicamentos que
 *    no son la misma es peor que dejar una sin emparejar. Los ambiguos y los
 *    no emparejados van al informe para que alguien decida.
 *    Con `--crear-productos` se crean los no emparejados que tienen stock o
 *    una compra en los últimos `--meses`; el resto del catálogo viejo de
 *    SYSVGES (más de 12 000 artículos, casi todos sin movimiento) no entra.
 *  - Stock (`stock.stkart` de la tienda 01): SYSVGES no lleva stock por lote,
 *    pero sí guarda lote y vencimiento en cada línea de compra (`detacom`). El
 *    stock actual se reparte entre las compras más recientes del artículo
 *    hasta cubrirlo: lo que hay en el anaquel es, casi siempre, lo último que
 *    entró. Lo que no alcanza a cubrirse queda en el lote `SYSVGES-SIN-LOTE`
 *    sin fecha, que FEFO nunca elige antes que uno fechado.
 *    `--cargar-stock` deja cada producto emparejado con el stock de SYSVGES
 *    usando InventarioService (ajustes con motivo, nunca escritura directa),
 *    así que el libro de movimientos explica el corte.
 *  - Compras: solo la cabecera de las compras de las que salen los lotes
 *    reconstruidos (este sistema no guarda el detalle de compra), para que cada
 *    lote conserve proveedor y documento de origen.
 *
 * QUÉ NO SE MIGRA, A PROPÓSITO
 *
 *  - Ventas y comprobantes (67 000 ventas): quedan en el respaldo .bak. El
 *    historial tributario ya está en SUNAT y en las carpetas del SFS.
 *  - Clientes: son datos personales sin cuenta en el portal.
 *  - Series BA01/FA01: este sistema emite con sus propias series; se informa
 *    el último número de SYSVGES, pero no se toca `series_comprobante`.
 *  - Afectación del IGV: SYSVGES marca `igvact = 0` en casi todo el catálogo
 *    y su significado fiscal hay que confirmarlo con el contador. Los
 *    productos nuevos quedan con el valor por omisión del sistema.
 *
 * Es idempotente: una segunda ejecución con los mismos CSV no crea nada ni
 * mueve stock. Sin `--aplicar` no escribe nada en la base.
 */
class ImportarSysvfarm extends Command
{
    private const LOTE_SIN_CODIGO = 'SYSVGES-SIN-LOTE';

    protected $signature = 'legado:importar-sysvfarm
        {carpeta : Carpeta con los CSV de scripts/extraer-sysvfarm.ps1}
        {--aplicar : Escribe en la base. Sin esta opción solo simula}
        {--crear-productos : Crea los artículos no emparejados que tienen stock o compras recientes}
        {--actualizar-precios : Copia el precio de venta de SYSVGES a los productos emparejados}
        {--actualizar-codigos : Reemplaza el código de barras de los productos ya mapeados por el de SYSVGES cuando difieren y nadie más lo usa}
        {--cargar-stock : Deja el stock de cada producto como en SYSVGES, en lotes reconstruidos}
        {--usuario= : ID del usuario responsable de los movimientos de stock}
        {--meses=12 : Antigüedad máxima de la última compra para crear un producto sin stock}';

    protected $description = 'Migra catálogo, proveedores y stock por lote desde la base sysvfarm de SYSVGES.';

    /** @var array<string, array<int, int>> entidad => [id_legado => id_destino] */
    private array $mapeo = [];

    public function handle(InventarioService $inventario): int
    {
        $carpeta = rtrim((string) $this->argument('carpeta'), '/\\');
        $aplicar = (bool) $this->option('aplicar');
        $usuarioId = $this->option('usuario') !== null ? (int) $this->option('usuario') : null;

        foreach (['articulos', 'proveedores', 'compras_lotes'] as $archivo) {
            if (! is_readable("{$carpeta}/{$archivo}.csv")) {
                $this->error("Falta {$carpeta}/{$archivo}.csv. Genéralo con scripts/extraer-sysvfarm.ps1.");

                return self::FAILURE;
            }
        }

        if ($usuarioId !== null && ! DB::table('usuarios')->where('id', $usuarioId)->exists()) {
            $this->error("No existe el usuario {$usuarioId}.");

            return self::FAILURE;
        }

        $articulos = $this->leerCsv("{$carpeta}/articulos.csv");
        $proveedores = $this->leerCsv("{$carpeta}/proveedores.csv");
        $lineasCompra = $this->leerCsv("{$carpeta}/compras_lotes.csv");
        $correlativos = is_readable("{$carpeta}/correlativos.csv") ? $this->leerCsv("{$carpeta}/correlativos.csv") : [];
        $fechaCorte = $this->fechaExtraccion($carpeta);

        $this->line("Extracción de SYSVGES: {$fechaCorte->toDateString()} · "
            .count($articulos).' artículos · '.count($proveedores).' proveedores · '
            .count($lineasCompra).' líneas de compra');
        $this->warn($aplicar ? 'Modo APLICAR: se escribirá en la base.' : 'Modo simulación: no se escribirá nada.');

        foreach (['articulo', 'proveedor', 'compra'] as $entidad) {
            $this->mapeo[$entidad] = DB::table('legado_sysvfarm_mapeo')
                ->where('entidad', $entidad)
                ->pluck('id_destino', 'id_legado')
                ->map(fn ($v) => (int) $v)
                ->all();
        }

        $planProveedores = $this->planificarProveedores($proveedores);
        $comprasPorArticulo = $this->agruparCompras($lineasCompra);
        $planProductos = $this->planificarProductos($articulos, $comprasPorArticulo, $fechaCorte);

        $informe = $carpeta.'/informe-'.now()->format('Ymd-His');
        $this->escribirInforme($informe, $planProveedores, $planProductos);
        $this->mostrarResumen($planProveedores, $planProductos, $correlativos, $fechaCorte);
        $this->line("Informe detallado: {$informe}");

        if (! $aplicar) {
            $this->info('Simulación terminada. Revisa el informe y repite con --aplicar.');

            return self::SUCCESS;
        }

        $this->aplicarProveedores($planProveedores);
        $creados = $this->aplicarProductos($planProductos);
        $this->info("Productos creados: {$creados}.");

        if ($this->option('cargar-stock')) {
            $cabeceras = $this->cabecerasDeCompra($lineasCompra);
            [$ajustados, $movimientos] = $this->aplicarStock($planProductos, $cabeceras, $inventario, $usuarioId, $fechaCorte);
            $this->info("Stock cargado en {$ajustados} productos con {$movimientos} movimientos.");
        }

        return self::SUCCESS;
    }

    /* =====================================================================
       PLANIFICACIÓN: solo lee
       ===================================================================== */

    /**
     * @param  list<array<string, string>>  $filas
     * @return list<array<string, mixed>>
     */
    private function planificarProveedores(array $filas): array
    {
        $porRuc = [];
        $porNombre = [];
        foreach (Proveedor::query()->get(['id', 'nombre', 'ruc']) as $p) {
            if ($p->ruc) {
                $porRuc[$p->ruc] = $p->id;
            }
            $porNombre[self::normalizar($p->nombre)][] = $p->id;
        }

        $plan = [];
        $planeadosPorRuc = [];
        foreach ($filas as $f) {
            $idLegado = (int) $f['num_prov'];
            $nombre = trim($f['razprov']) !== '' ? trim($f['razprov']) : 'PROVEEDOR SYSVGES '.$idLegado;
            $ruc = preg_replace('/\D/', '', $f['rucprov'] ?? '');
            $ruc = strlen($ruc) === 11 ? $ruc : null;
            $paso = ['id_legado' => $idLegado, 'nombre' => $nombre, 'ruc' => $ruc, 'fila' => $f];

            $destino = $this->mapeo['proveedor'][$idLegado] ?? null;
            if ($destino !== null) {
                $plan[] = $paso + ['resultado' => 'emparejado', 'metodo' => 'mapeo', 'id_destino' => $destino];
            } elseif ($ruc !== null && isset($porRuc[$ruc])) {
                $plan[] = $paso + ['resultado' => 'emparejado', 'metodo' => 'ruc', 'id_destino' => $porRuc[$ruc]];
            } elseif ($ruc === null && count($porNombre[self::normalizar($nombre)] ?? []) === 1) {
                $plan[] = $paso + ['resultado' => 'emparejado', 'metodo' => 'nombre', 'id_destino' => $porNombre[self::normalizar($nombre)][0]];
            } elseif ($ruc !== null && isset($planeadosPorRuc[$ruc])) {
                /* RUC repetido dentro de SYSVGES: los dos códigos apuntan al mismo proveedor. */
                $plan[] = $paso + ['resultado' => 'mismo_ruc', 'metodo' => 'ruc', 'id_destino' => null, 'ruc_de' => $planeadosPorRuc[$ruc]];
            } else {
                $plan[] = $paso + ['resultado' => 'nuevo', 'metodo' => 'creado', 'id_destino' => null];
                if ($ruc !== null) {
                    $planeadosPorRuc[$ruc] = $idLegado;
                }
            }
        }

        return $plan;
    }

    /**
     * @param  list<array<string, string>>  $articulos
     * @param  array<int, list<array<string, mixed>>>  $comprasPorArticulo
     * @return list<array<string, mixed>>
     */
    private function planificarProductos(array $articulos, array $comprasPorArticulo, Carbon $fechaCorte): array
    {
        $porBarras = [];
        $porNombre = [];
        $claves = [];
        $existentes = [];
        foreach (Producto::query()->get(['id', 'nombre', 'concentracion', 'presentacion', 'laboratorio', 'tipo', 'adicional', 'codigo_barras', 'principio_activo', 'precio', 'stock']) as $p) {
            $existentes[$p->id] = $p;
            if ($p->codigo_barras) {
                $porBarras[trim($p->codigo_barras)][] = $p->id;
            }
            foreach (array_unique([self::normalizar($p->nombre), self::normalizar($p->nombre.' '.$p->concentracion)]) as $n) {
                $porNombre[$n][$p->id] = $p->id;
            }
            $claves[self::claveIdentidad($p->nombre, $p->concentracion, $p->presentacion, $p->laboratorio, $p->tipo, $p->adicional)] = true;
        }

        $limiteCompra = $fechaCorte->copy()->subMonths(max(0, (int) $this->option('meses')))->toDateString();
        $barrasPlaneadas = [];
        $plan = [];

        /* Dueño de cada producto: el artículo de SYSVGES que ya le corresponde.
           Un artículo sin mapeo no puede caer, por nombre o por código de
           barras, sobre un producto que ya es de otro artículo: con
           --cargar-stock el último en procesarse dejaría el stock del producto
           como el suyo (el 2026-12-07 dos fichas viejas sin stock de COMPLEJO B
           habrían puesto en 0 las 300 unidades del producto 3570). */
        $duenos = [];
        foreach ($this->mapeo['articulo'] ?? [] as $legado => $destino) {
            if (isset($existentes[$destino])) {
                $duenos[$destino] ??= (int) $legado;
            }
        }

        foreach ($articulos as $a) {
            $numArt = (int) $a['num_art'];
            $stockLegado = self::numero($a['stock']) ?? 0.0;
            $stock = max(0, (int) floor($stockLegado));
            $compras = $comprasPorArticulo[$numArt] ?? [];
            $ultimaCompra = $compras[0]['feccom'] ?? null;
            $codbar = trim($a['codbar'] ?? '');
            $paso = [
                'num_art' => $numArt,
                'nomart' => trim($a['nomart']),
                'stock_legado' => $stockLegado,
                'stock' => $stock,
                'precio' => round(self::numero($a['prevta']) ?? 0, 2),
                'ultima_compra' => $ultimaCompra,
                'articulo' => $a,
                'id_destino' => null,
                'metodo' => null,
                'detalle' => '',
                'lotes' => [],
            ];

            if ($stockLegado < 0) {
                $paso['detalle'] = "stock negativo en SYSVGES ({$stockLegado}): se carga 0. ";
            } elseif ($stockLegado != $stock) {
                $paso['detalle'] = "stock fraccionario en SYSVGES ({$stockLegado}): se carga {$stock}. ";
            }

            /* 1. Correspondencia guardada en una ejecución anterior. */
            $mapeado = $this->mapeo['articulo'][$numArt] ?? null;
            if ($mapeado !== null && isset($existentes[$mapeado])) {
                $actual = trim((string) $existentes[$mapeado]->codigo_barras);
                if ($codbar !== '' && $actual !== '' && $actual !== $codbar) {
                    $otros = array_diff($porBarras[$codbar] ?? [], [$mapeado]);
                    if ($otros === [] && ! isset($barrasPlaneadas[$codbar])) {
                        $paso['codigo_barras_nuevo'] = $codbar;
                        $barrasPlaneadas[$codbar] = true;
                        $paso['detalle'] .= "código de barras {$actual} → {$codbar}. ";
                    } else {
                        $paso['detalle'] .= "código de barras distinto ({$codbar}), pero ya lo usa el producto ".implode(', ', $otros).'. ';
                    }
                }
                $plan[] = $this->conLotes($paso + ['resultado' => 'emparejado'], 'mapeo', $mapeado, $compras, $a);

                continue;
            }

            /* 2. Código de barras: identifica el envase, no admite dudas si es único. */
            $porCodigo = $codbar !== '' ? ($porBarras[$codbar] ?? []) : [];
            if (count($porCodigo) === 1) {
                if ($colision = $this->colision($duenos, $porCodigo[0], $numArt, 'código de barras')) {
                    $plan[] = array_replace($paso, ['resultado' => 'colision', 'id_destino' => $porCodigo[0], 'detalle' => $paso['detalle'].$colision]);

                    continue;
                }
                $duenos[$porCodigo[0]] = $numArt;
                $plan[] = $this->conLotes($paso + ['resultado' => 'emparejado'], 'codigo_barras', $porCodigo[0], $compras, $a);

                continue;
            }

            /* 3. Nombre exacto normalizado, con o sin concentración. */
            $candidatos = array_values($porNombre[self::normalizar($paso['nomart'])] ?? []);
            if (count($porCodigo) === 0 && count($candidatos) === 1) {
                if ($colision = $this->colision($duenos, $candidatos[0], $numArt, 'nombre')) {
                    $plan[] = array_replace($paso, ['resultado' => 'colision', 'id_destino' => $candidatos[0], 'detalle' => $paso['detalle'].$colision]);

                    continue;
                }
                $duenos[$candidatos[0]] = $numArt;
                $plan[] = $this->conLotes($paso + ['resultado' => 'emparejado'], 'nombre', $candidatos[0], $compras, $a);

                continue;
            }

            if (count($porCodigo) > 1 || count($candidatos) > 1) {
                $ids = array_unique(array_merge($porCodigo, $candidatos));
                $paso['detalle'] .= 'varios productos posibles: '.implode(', ', $ids);
                $plan[] = $paso + ['resultado' => 'ambiguo'];

                continue;
            }

            /* 4. No existe aquí: ¿vale la pena crearlo? */
            $reciente = $ultimaCompra !== null && $ultimaCompra >= $limiteCompra;
            if ($stock <= 0 && ! $reciente) {
                $plan[] = array_replace($paso, ['resultado' => 'fuera_de_alcance', 'detalle' => $paso['detalle'].'sin stock ni compras recientes']);

                continue;
            }
            if ($paso['precio'] <= 0) {
                $plan[] = array_replace($paso, ['resultado' => 'no_creable', 'detalle' => $paso['detalle'].'sin precio de venta en SYSVGES']);

                continue;
            }

            $nuevo = $this->datosProductoNuevo($a);
            $clave = self::claveIdentidad($nuevo['nombre'], $nuevo['concentracion'], $nuevo['presentacion'], $nuevo['laboratorio'], $nuevo['tipo'], null);
            if (isset($claves[$clave])) {
                $plan[] = array_replace($paso, ['resultado' => 'no_creable', 'detalle' => $paso['detalle'].'otro producto tiene el mismo nombre, laboratorio y presentación']);

                continue;
            }
            $claves[$clave] = true;

            if ($codbar !== '' && ! isset($porBarras[$codbar]) && ! isset($barrasPlaneadas[$codbar])) {
                $nuevo['codigo_barras'] = $codbar;
                $barrasPlaneadas[$codbar] = true;
            }

            $plan[] = $this->conLotes($paso + ['resultado' => 'nuevo', 'nuevo' => $nuevo], 'creado', null, $compras, $a);
        }

        return $plan;
    }

    /**
     * Motivo por el que un artículo sin mapeo no puede quedarse con el
     * producto, o null si el producto está libre.
     *
     * @param  array<int, int>  $duenos  producto_id => num_art que ya lo tiene
     */
    private function colision(array $duenos, int $productoId, int $numArt, string $via): ?string
    {
        $dueno = $duenos[$productoId] ?? null;
        if ($dueno === null || $dueno === $numArt) {
            return null;
        }

        return "coincide por {$via} con el producto {$productoId}, que ya es del artículo SYSVGES {$dueno}: no se empareja ni se toca su stock";
    }

    /**
     * @param  array<string, mixed>  $paso
     * @param  list<array<string, mixed>>  $compras
     * @param  array<string, string>  $articulo
     * @return array<string, mixed>
     */
    private function conLotes(array $paso, string $metodo, ?int $idDestino, array $compras, array $articulo): array
    {
        $paso['metodo'] = $metodo;
        $paso['id_destino'] = $idDestino;
        $paso['lotes'] = $this->reconstruirLotes($paso['stock'], $compras, trim($articulo['codmed'] ?? ''));

        return $paso;
    }

    /**
     * Reparte el stock actual entre las compras más recientes del artículo.
     *
     * Solo cuentan las líneas compradas en la misma unidad que la ficha del
     * artículo: una compra por caja con una ficha por unidad necesitaría un
     * factor de conversión que SYSVGES no deja claro, y adivinarlo inventaría
     * cantidades. Esas unidades caen en el lote sin código.
     *
     * @param  list<array<string, mixed>>  $compras  ordenadas de la más reciente a la más antigua
     * @return list<array{codigo: string, cantidad: int, vence: ?string, costo: ?float, num_com: ?int}>
     */
    private function reconstruirLotes(int $stock, array $compras, string $codmedArticulo): array
    {
        $lotes = [];
        $pendiente = $stock;

        foreach ($compras as $c) {
            if ($pendiente <= 0) {
                break;
            }
            if ($c['codigo'] === '' || $c['cantidad'] <= 0 || ($codmedArticulo !== '' && $c['codmed'] !== $codmedArticulo)) {
                continue;
            }

            $toma = min($pendiente, $c['cantidad']);
            $pendiente -= $toma;

            if (isset($lotes[$c['codigo']])) {
                $lotes[$c['codigo']]['cantidad'] += $toma;
            } else {
                $lotes[$c['codigo']] = [
                    'codigo' => $c['codigo'],
                    'cantidad' => $toma,
                    'vence' => $c['fecven'],
                    'costo' => $c['costo'],
                    'num_com' => $c['num_com'],
                ];
            }
        }

        if ($pendiente > 0) {
            $lotes[self::LOTE_SIN_CODIGO] = ['codigo' => self::LOTE_SIN_CODIGO, 'cantidad' => $pendiente, 'vence' => null, 'costo' => null, 'num_com' => null];
        }

        return array_values($lotes);
    }

    /**
     * @param  list<array<string, string>>  $lineas
     * @return array<int, list<array<string, mixed>>>
     */
    private function agruparCompras(array $lineas): array
    {
        $porArticulo = [];
        foreach ($lineas as $l) {
            $fecha = self::fecha($l['feccom']);
            if ($fecha === null) {
                continue;
            }
            $porArticulo[(int) $l['num_art']][] = [
                'num_com' => (int) $l['num_com'],
                'item' => (int) $l['item'],
                'feccom' => $fecha,
                'codmed' => trim($l['codmed']),
                'cantidad' => (int) floor(self::numero($l['canart']) ?? 0),
                'costo' => self::numero($l['preart']),
                'codigo' => mb_substr(Str::upper(trim($l['nrolote'] ?? '')), 0, 60),
                'fecven' => self::fecha($l['fecven']),
            ];
        }

        foreach ($porArticulo as &$compras) {
            usort($compras, fn ($a, $b) => [$b['feccom'], $b['num_com'], $b['item']] <=> [$a['feccom'], $a['num_com'], $a['item']]);
        }

        return $porArticulo;
    }

    /**
     * @param  list<array<string, string>>  $lineas
     * @return array<int, array<string, mixed>>
     */
    private function cabecerasDeCompra(array $lineas): array
    {
        $cabeceras = [];
        foreach ($lineas as $l) {
            $cabeceras[(int) $l['num_com']] ??= [
                'num_prov' => (int) $l['num_prov'],
                'fecha' => self::fecha($l['feccom']),
                'documento' => trim($l['coddoc'].' '.$l['nrodoc']),
                'total' => round(self::numero($l['total_compra']) ?? 0, 2),
            ];
        }

        return $cabeceras;
    }

    /**
     * @param  array<string, string>  $a
     * @return array<string, mixed>
     */
    private function datosProductoNuevo(array $a): array
    {
        $nombre = preg_replace('/\s+/', ' ', trim($a['nomart']));
        $unidad = Str::upper(trim($a['unidad'] ?? ''));
        $unidad = $unidad === '' || $unidad === 'UND' ? 'UNIDAD' : $unidad;
        $laboratorio = trim($a['laboratorio'] ?? '');
        $principio = trim($a['principio_activo'] ?? '');

        preg_match('/(\d+(?:[.,]\d+)?\s?(?:MCG|MG|GR|G|ML|UI|%)(?:\s?\/\s?\d*(?:[.,]\d+)?\s?(?:ML|MG|G))?)(?![A-Z])/', Str::upper($nombre), $m);

        return [
            'nombre' => $nombre,
            'concentracion' => $m[1] ?? '',
            'presentacion' => Str::ucfirst(Str::lower($unidad)),
            'laboratorio' => $laboratorio !== '' ? $laboratorio : 'SIN LABORATORIO',
            'laboratorio_fabricante' => $laboratorio !== '' ? $laboratorio : null,
            'tipo' => $unidad,
            'principio_activo' => $principio !== '' ? $principio : null,
            'stock' => 0,
            'stock_minimo' => max(0, (int) (self::numero($a['stkmin']) ?? 0)),
            'precio' => round(self::numero($a['prevta']) ?? 0, 2),
        ];
    }

    /* =====================================================================
       APLICACIÓN: escribe, en transacciones cortas
       ===================================================================== */

    /** @param  list<array<string, mixed>>  $plan */
    private function aplicarProveedores(array $plan): void
    {
        DB::transaction(function () use ($plan) {
            $creados = [];
            foreach ($plan as $p) {
                $destino = $p['id_destino'];
                if ($p['resultado'] === 'nuevo') {
                    $f = $p['fila'];
                    $destino = Proveedor::create([
                        'nombre' => mb_substr($p['nombre'], 0, 160),
                        'ruc' => $p['ruc'],
                        'telefono' => trim($f['telprov'] ?? '') !== '' ? mb_substr(trim($f['telprov']), 0, 40) : null,
                        'direccion' => trim($f['dirprov'] ?? '') !== '' ? mb_substr(trim($f['dirprov']), 0, 255) : null,
                        'activo' => (int) ($f['activo'] ?? 1) === 1,
                    ])->id;
                    $creados[$p['id_legado']] = $destino;
                } elseif ($p['resultado'] === 'mismo_ruc') {
                    $destino = $creados[$p['ruc_de']] ?? $this->mapeo['proveedor'][$p['ruc_de']] ?? null;
                }
                if ($destino !== null) {
                    $this->guardarMapeo('proveedor', $p['id_legado'], $destino, $p['metodo']);
                }
            }
        });
    }

    /** @param  list<array<string, mixed>>  $plan */
    private function aplicarProductos(array &$plan): int
    {
        $crear = (bool) $this->option('crear-productos');
        $precios = (bool) $this->option('actualizar-precios');
        $codigos = (bool) $this->option('actualizar-codigos');
        $creados = 0;

        foreach ($plan as &$p) {
            if ($p['resultado'] === 'nuevo' && $crear) {
                DB::transaction(function () use (&$p, &$creados) {
                    $p['id_destino'] = Producto::create($p['nuevo'])->id;
                    $this->guardarMapeo('articulo', $p['num_art'], $p['id_destino'], 'creado');
                    $creados++;
                });
            } elseif ($p['resultado'] === 'emparejado') {
                DB::transaction(function () use ($p, $precios, $codigos) {
                    $producto = Producto::query()->lockForUpdate()->find($p['id_destino']);
                    $codbar = trim($p['articulo']['codbar'] ?? '');
                    if ($codbar !== '' && ! $producto->codigo_barras
                        && ! Producto::where('codigo_barras', $codbar)->exists()) {
                        $producto->codigo_barras = $codbar;
                    }
                    $nuevoCodigo = $p['codigo_barras_nuevo'] ?? null;
                    if ($codigos && $nuevoCodigo !== null
                        && ! Producto::where('codigo_barras', $nuevoCodigo)->where('id', '!=', $producto->id)->exists()) {
                        $producto->codigo_barras = $nuevoCodigo;
                    }
                    if (! $producto->principio_activo && trim($p['articulo']['principio_activo'] ?? '') !== '') {
                        $producto->principio_activo = trim($p['articulo']['principio_activo']);
                    }
                    if ($precios && $p['precio'] > 0) {
                        $producto->precio = $p['precio'];
                    }
                    $producto->save();
                    $this->guardarMapeo('articulo', $p['num_art'], $producto->id, $p['metodo']);
                });
            }
        }

        return $creados;
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     * @param  array<int, array<string, mixed>>  $cabeceras
     * @return array{0: int, 1: int}
     */
    private function aplicarStock(array $plan, array $cabeceras, InventarioService $inventario, ?int $usuarioId, Carbon $fechaCorte): array
    {
        $motivo = "Corte de migración desde SYSVGES (extracción del {$fechaCorte->toDateString()})";
        $ajustados = 0;
        $movimientos = 0;

        foreach ($plan as $p) {
            if ($p['id_destino'] === null || ! in_array($p['resultado'], ['emparejado', 'nuevo'], true)) {
                continue;
            }

            $hechos = DB::transaction(function () use ($p, $cabeceras, $inventario, $usuarioId, $motivo) {
                $producto = Producto::query()->lockForUpdate()->findOrFail($p['id_destino']);
                $existentes = Lote::query()->where('producto_id', $producto->id)->lockForUpdate()->get()->keyBy('codigo_lote');
                $objetivo = collect($p['lotes'])->keyBy('codigo');
                $hechos = 0;

                /* Primero se vacía lo que SYSVGES no tiene, después se llena lo que sí:
                   así el stock del libro nunca pasa por un valor inflado. */
                foreach ($existentes as $codigo => $lote) {
                    if ($lote->cantidad_actual > 0 && ! $objetivo->has($codigo)) {
                        $inventario->ajustar($producto, $lote, 0, $motivo, $usuarioId);
                        $producto->refresh();
                        $hechos++;
                    }
                }

                foreach ($objetivo as $codigo => $l) {
                    $compraId = $l['num_com'] !== null ? $this->compraDeLote($l['num_com'], $cabeceras) : null;
                    $lote = $existentes->get($codigo);

                    if ($lote === null) {
                        $inventario->ingresar($producto, $l['cantidad'], $codigo, $l['vence'], $l['costo'], $compraId,
                            $usuarioId, 'ajuste', $motivo, 'migracion_sysvfarm', null);
                        $hechos++;

                        continue;
                    }

                    if ($lote->cantidad_actual !== $l['cantidad']) {
                        $inventario->ajustar($producto, $lote, $l['cantidad'], $motivo, $usuarioId);
                        $producto->refresh();
                        $hechos++;
                    }
                    $lote->refresh();
                    $lote->fecha_vencimiento ??= $l['vence'];
                    $lote->costo_unitario ??= $l['costo'];
                    $lote->compra_id ??= $compraId;
                    $lote->save();
                }

                return $hechos;
            });

            if ($hechos > 0) {
                $ajustados++;
                $movimientos += $hechos;
            }
        }

        return [$ajustados, $movimientos];
    }

    /** @param  array<int, array<string, mixed>>  $cabeceras */
    private function compraDeLote(int $numCom, array $cabeceras): ?int
    {
        if (isset($this->mapeo['compra'][$numCom])) {
            return $this->mapeo['compra'][$numCom];
        }

        $c = $cabeceras[$numCom] ?? null;
        $proveedorId = $c !== null ? ($this->mapeo['proveedor'][$c['num_prov']] ?? null) : null;
        if ($proveedorId === null || $c['fecha'] === null) {
            return null;
        }

        $compra = Compra::firstOrCreate(['numero_compra' => 'SYSV-'.$numCom], [
            'proveedor_id' => $proveedorId,
            'fecha_compra' => $c['fecha'],
            'estado' => 'recibida',
            'total' => $c['total'],
            'observaciones' => "Importada de SYSVGES. Documento {$c['documento']}.",
        ]);
        $this->guardarMapeo('compra', $numCom, $compra->id, 'creado');

        return $compra->id;
    }

    private function guardarMapeo(string $entidad, int $idLegado, int $idDestino, string $metodo): void
    {
        DB::table('legado_sysvfarm_mapeo')->upsert(
            [['entidad' => $entidad, 'id_legado' => $idLegado, 'id_destino' => $idDestino, 'metodo' => $metodo, 'created_at' => now(), 'updated_at' => now()]],
            ['entidad', 'id_legado'],
            ['id_destino', 'metodo', 'updated_at'],
        );
        $this->mapeo[$entidad][$idLegado] = $idDestino;
    }

    /* =====================================================================
       INFORME
       ===================================================================== */

    /**
     * @param  list<array<string, mixed>>  $proveedores
     * @param  list<array<string, mixed>>  $productos
     */
    private function escribirInforme(string $carpeta, array $proveedores, array $productos): void
    {
        if (! is_dir($carpeta)) {
            mkdir($carpeta, 0775, true);
        }

        $this->escribirCsv("{$carpeta}/proveedores.csv", ['num_prov', 'nombre', 'ruc', 'resultado', 'metodo', 'proveedor_id'],
            array_map(fn ($p) => [$p['id_legado'], $p['nombre'], $p['ruc'], $p['resultado'], $p['metodo'], $p['id_destino']], $proveedores));

        $this->escribirCsv("{$carpeta}/productos.csv", ['num_art', 'nomart', 'stock_sysvges', 'precio', 'ultima_compra', 'resultado', 'metodo', 'producto_id', 'detalle'],
            array_map(fn ($p) => [$p['num_art'], $p['nomart'], $p['stock_legado'], $p['precio'], $p['ultima_compra'], $p['resultado'], $p['metodo'], $p['id_destino'], trim($p['detalle'])], $productos));

        $filas = [];
        foreach ($productos as $p) {
            foreach ($p['lotes'] as $l) {
                $filas[] = [$p['num_art'], $p['nomart'], $p['resultado'], $p['id_destino'], $l['codigo'], $l['cantidad'], $l['vence'], $l['costo'], $l['num_com']];
            }
        }
        $this->escribirCsv("{$carpeta}/lotes.csv", ['num_art', 'nomart', 'resultado', 'producto_id', 'codigo_lote', 'cantidad', 'vence', 'costo_unitario', 'num_com'], $filas);
    }

    /**
     * @param  list<array<string, mixed>>  $proveedores
     * @param  list<array<string, mixed>>  $productos
     * @param  list<array<string, string>>  $correlativos
     */
    private function mostrarResumen(array $proveedores, array $productos, array $correlativos, Carbon $fechaCorte): void
    {
        $this->newLine();
        $this->table(['Proveedores', 'Cantidad'], collect($proveedores)->countBy('resultado')->map(fn ($n, $k) => [$k, $n])->values()->all());

        $porResultado = collect($productos)->groupBy('resultado')->map(fn ($g, $k) => [
            $k, $g->count(), $g->where('stock', '>', 0)->count(), $g->sum('stock'),
        ])->values()->all();
        $this->table(['Productos', 'Artículos', 'Con stock', 'Unidades'], $porResultado);

        $conLotes = collect($productos)->whereIn('resultado', ['emparejado', 'nuevo'])->pluck('lotes')->flatten(1);
        $hoy = $fechaCorte->toDateString();
        $this->table(['Stock a cargar (emparejados y nuevos)', 'Unidades'], [
            ['En lotes con código y vencimiento', $conLotes->where('codigo', '!=', self::LOTE_SIN_CODIGO)->sum('cantidad')],
            ['En '.self::LOTE_SIN_CODIGO, $conLotes->where('codigo', self::LOTE_SIN_CODIGO)->sum('cantidad')],
            ['De ellas en lotes ya vencidos', $conLotes->filter(fn ($l) => $l['vence'] !== null && $l['vence'] < $hoy)->sum('cantidad')],
        ]);

        $codigos = collect($productos)->filter(fn ($p) => isset($p['codigo_barras_nuevo']));
        if ($codigos->isNotEmpty()) {
            $this->table(['Código de barras a reemplazar (--actualizar-codigos)', 'Producto', 'Actual', 'SYSVGES'],
                $codigos->map(fn ($p) => [$p['num_art'].' '.$p['nomart'], $p['id_destino'],
                    Producto::query()->whereKey($p['id_destino'])->value('codigo_barras'), $p['codigo_barras_nuevo']])->values()->all());
        }

        $colisiones = collect($productos)->where('resultado', 'colision');
        if ($colisiones->isNotEmpty()) {
            $this->warn($colisiones->count().' artículos de SYSVGES coinciden con productos que ya tienen otro artículo asignado; no se emparejan (detalle en productos.csv):');
            foreach ($colisiones as $c) {
                $this->line("  {$c['num_art']} {$c['nomart']} (stock {$c['stock']}) → producto {$c['id_destino']}");
            }
        }

        $sinEmparejar = collect($productos)->whereIn('resultado', ['ambiguo', 'no_creable', 'colision'])->where('stock', '>', 0)->sum('stock');
        if ($sinEmparejar > 0) {
            $this->warn("{$sinEmparejar} unidades con stock en SYSVGES no tienen producto destino (ambiguos o no creables): revisa productos.csv.");
        }

        $emparejados = collect($productos)->where('resultado', 'emparejado')->pluck('id_destino')->all();
        $intactos = Producto::query()->where('stock', '>', 0)->whereNotIn('id', $emparejados)->count();
        if ($intactos > 0) {
            $this->warn("{$intactos} productos de este sistema tienen stock y no corresponden a ningún artículo de SYSVGES: --cargar-stock no los toca.");
        }

        $series = collect($correlativos)->filter(fn ($c) => in_array($c['serie'] ?? '', ['BA01', 'FA01'], true));
        foreach ($series as $c) {
            $this->line("Último número en SYSVGES: {$c['serie']} {$c['ultimo']} (informativo; no se modifica series_comprobante).");
        }
        $this->line('La afectación del IGV no se migra: confírmala con el contador antes de vender los productos nuevos.');
    }

    /* =====================================================================
       UTILIDADES
       ===================================================================== */

    /** @return list<array<string, string>> */
    private function leerCsv(string $ruta): array
    {
        $manejador = fopen($ruta, 'rb');
        /* Export-Csv de Windows PowerShell escribe BOM y entrecomilla todo. Si el
           BOM se quita después de leer, la cabecera queda como `"num_prov"` con
           comillas literales: hay que saltarlo antes de que lo vea fgetcsv. */
        if (fread($manejador, 3) !== "\xEF\xBB\xBF") {
            rewind($manejador);
        }
        $cabecera = fgetcsv($manejador, null, ',', '"', '');
        if ($cabecera === false) {
            fclose($manejador);

            return [];
        }
        $cabecera = array_map(fn ($c) => strtolower(trim((string) $c)), $cabecera);

        $filas = [];
        while (($valores = fgetcsv($manejador, null, ',', '"', '')) !== false) {
            if ($valores === [null]) {
                continue;
            }
            $filas[] = array_combine($cabecera, array_map(fn ($v) => (string) $v, array_pad($valores, count($cabecera), '')));
        }
        fclose($manejador);

        return $filas;
    }

    /** @param  list<list<mixed>>  $filas */
    private function escribirCsv(string $ruta, array $cabecera, array $filas): void
    {
        $manejador = fopen($ruta, 'wb');
        fwrite($manejador, "\xEF\xBB\xBF");
        fputcsv($manejador, $cabecera, ',', '"', '');
        foreach ($filas as $fila) {
            fputcsv($manejador, $fila, ',', '"', '');
        }
        fclose($manejador);
    }

    private function fechaExtraccion(string $carpeta): Carbon
    {
        if (is_readable("{$carpeta}/extraccion.csv")) {
            foreach ($this->leerCsv("{$carpeta}/extraccion.csv") as $f) {
                if (($f['archivo'] ?? '') === 'extraido_en') {
                    return Carbon::parse($f['filas']);
                }
            }
        }

        return now();
    }

    private static function normalizar(?string $texto): string
    {
        return trim(preg_replace('/[^A-Z0-9]+/', ' ', Str::upper(Str::ascii((string) $texto))));
    }

    private static function claveIdentidad(?string ...$partes): string
    {
        return implode('|', array_map(fn ($p) => $p === null ? "\0" : self::normalizar($p), $partes));
    }

    private static function numero(?string $valor): ?float
    {
        $valor = trim((string) $valor);

        return $valor === '' ? null : (float) str_replace(',', '.', $valor);
    }

    /** Las fechas vacías de SYSVGES llegan como 1900-01-01. */
    private static function fecha(?string $valor): ?string
    {
        $valor = trim((string) $valor);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && $valor > '1901-01-01' ? $valor : null;
    }
}
