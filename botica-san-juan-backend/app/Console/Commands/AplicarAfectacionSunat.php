<?php

namespace App\Console\Commands;

use App\Models\Producto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Aplica al catálogo la afectación de IGV deducida del histórico firmado de SFS.
 * ---------------------------------------------------------------------------
 * DE DÓNDE SALE LA VERDAD
 *
 * No de `igvact` de SYSVGES —que está en 0 en casi todo el catálogo y nadie
 * confirmó qué significa— sino de lo que la botica REALMENTE declaró a la SUNAT
 * en cada comprobante firmado. `sunat:extraer-exonerados` leyó esos XML y dejó,
 * por producto, si se emitió como gravado (10) o exonerado (20) y cuántas veces.
 * Este comando traslada esa decisión a `producto.tipo_afectacion_igv`.
 *
 * CÓMO SE EMPAREJA (por código, con respaldo por nombre)
 *
 * El código del comprobante es el `nroart` de SYSVGES, estable en el tiempo; el
 * NOMBRE no lo es (un mismo nroart se emitió como "…X100 TAB" y luego
 * "…X100UND"), así que emparejar por nombre erraría. Pero el catálogo nuevo no
 * guarda el `nroart`: la migración solo dejó, en `legado_sysvfarm_mapeo`, el
 * `num_art` → id de producto. El puente es:
 *
 *     nroart  --(articulos.csv de la extracción)-->  num_art  --(mapeo)-->  producto
 *
 * Por eso se necesita la carpeta de la extracción. Si una línea no se resuelve
 * por código, se intenta por nombre normalizado, y solo si hay UN candidato:
 * unir dos fichas distintas es peor que dejar una sin tocar.
 *
 * LOS CONFLICTOS NO SE TOCAN
 *
 * Un producto que en el histórico aparece unas veces gravado y otras exonerado
 * (`conflicto`) NO se decide aquí: se deja en el valor por defecto (10) y se
 * exporta a un CSV para que lo resuelva el contador. Adivinar la afectación de
 * un medicamento es exactamente lo que no debe hacer un script.
 *
 * Sin `--aplicar` solo simula. Es idempotente.
 */
class AplicarAfectacionSunat extends Command
{
    protected $signature = 'sunat:aplicar-afectacion
        {afectacion : Ruta del JSON de sunat:extraer-exonerados}
        {--extraccion= : Carpeta de la extracción SYSVGES (articulos.csv) para mapear nroart->num_art}
        {--salida= : Ruta del CSV con los productos en conflicto (por defecto, junto al JSON)}
        {--aplicar : Escribe en la base. Sin esta opción solo simula}';

    protected $description = 'Marca productos como exonerados (20) o gravados (10) según lo declarado a SUNAT en los XML históricos.';

    public function handle(): int
    {
        $rutaJson = (string) $this->argument('afectacion');
        if (! is_readable($rutaJson)) {
            $this->error("No se puede leer el JSON de afectación: {$rutaJson}");

            return self::FAILURE;
        }

        $entradas = json_decode((string) file_get_contents($rutaJson), true);
        if (! is_array($entradas)) {
            $this->error('El JSON de afectación no tiene el formato esperado (se esperaba una lista).');

            return self::FAILURE;
        }

        $aplicar = (bool) $this->option('aplicar');

        $nroartANumart = $this->mapaNroartANumart();
        $numartAProducto = DB::table('legado_sysvfarm_mapeo')
            ->where('entidad', 'articulo')
            ->pluck('id_destino', 'id_legado')
            ->map(fn ($v) => (int) $v)
            ->all();
        $productosPorNombre = $this->indexarPorNombre();

        if ($nroartANumart === [] && $numartAProducto === []) {
            $this->warn('Sin articulos.csv ni mapeo SYSVGES: el emparejamiento por código no es posible, solo por nombre.');
        }

        /** @var array<int,string> $destino  producto_id => afectacion a aplicar (10|20) */
        $destino = [];
        /** @var list<array<string,mixed>> $conflictos */
        $conflictos = [];
        $sinProducto = 0;
        $porCodigo = 0;
        $porNombre = 0;

        foreach ($entradas as $e) {
            if (! is_array($e)) {
                continue;
            }

            $codigo = trim((string) ($e['codigo'] ?? ''));
            $descripcion = trim((string) ($e['descripcion'] ?? ''));
            $afectacion = (string) ($e['afectacion'] ?? '');
            $conflicto = (bool) ($e['conflicto'] ?? false);

            [$productoId, $via] = $this->resolverProducto($codigo, $descripcion, $nroartANumart, $numartAProducto, $productosPorNombre);

            if ($conflicto) {
                $conflictos[] = [
                    'codigo' => $codigo,
                    'descripcion' => $descripcion,
                    'detalle_conteo' => (string) ($e['detalle_conteo'] ?? ''),
                    'veces' => (int) ($e['veces'] ?? 0),
                    'producto_id' => $productoId,
                    'producto_nombre' => $productoId !== null ? (Producto::find($productoId)?->nombre ?? '') : '',
                ];

                // Se deja explícitamente en el valor por defecto (10): ni el
                // script ni una ejecución anterior deben dejarlo en 20.
                if ($productoId !== null) {
                    $destino[$productoId] = Producto::GRAVADO;
                }

                continue;
            }

            if (! in_array($afectacion, [Producto::GRAVADO, Producto::EXONERADO], true)) {
                // 30 (inafecto) no sale del histórico de una botica; se ignora.
                continue;
            }

            if ($productoId === null) {
                $sinProducto++;

                continue;
            }

            $via === 'codigo' ? $porCodigo++ : $porNombre++;

            // Si un producto cae en dos entradas, gana la exoneración: basta que
            // alguna vez se declarara exonerado sin conflicto para no cobrar IGV.
            if (($destino[$productoId] ?? null) !== Producto::EXONERADO) {
                $destino[$productoId] = $afectacion;
            }
        }

        $exonerados = count(array_filter($destino, fn ($a) => $a === Producto::EXONERADO));
        $gravados = count($destino) - $exonerados;

        $rutaCsv = $this->exportarConflictos($conflictos, $rutaJson);

        $this->table(['Métrica', 'Valor'], [
            ['Entradas en el JSON', count($entradas)],
            ['Emparejadas por código (nroart→num_art→mapeo)', $porCodigo],
            ['Emparejadas por nombre (respaldo)', $porNombre],
            ['Sin producto en el catálogo (se omiten)', $sinProducto],
            ['En conflicto (se dejan en 10, al CSV)', count($conflictos)],
            ['→ Exonerados (20) a aplicar', $exonerados],
            ['→ Gravados (10) a confirmar', $gravados],
        ]);
        $this->line("CSV de conflictos: {$rutaCsv}");

        if (! $aplicar) {
            $this->info('Simulación: no se escribió nada. Repite con --aplicar para aplicar los cambios.');

            return self::SUCCESS;
        }

        $cambiados = $this->aplicar($destino);
        $this->info("Productos actualizados: {$cambiados} (exonerados y gravados confirmados).");

        return self::SUCCESS;
    }

    /**
     * nroart (string, tal cual va en el comprobante) → num_art (int de la migración).
     *
     * @return array<string,int>
     */
    private function mapaNroartANumart(): array
    {
        $carpeta = $this->option('extraccion');
        if ($carpeta === null) {
            return [];
        }

        $ruta = rtrim((string) $carpeta, '/\\').'/articulos.csv';
        if (! is_readable($ruta)) {
            $this->warn("No se encontró articulos.csv en la extracción: {$ruta}. Solo se emparejará por nombre.");

            return [];
        }

        $manejador = fopen($ruta, 'r');
        if ($manejador === false) {
            return [];
        }

        $cabecera = fgetcsv($manejador);
        if ($cabecera === false) {
            fclose($manejador);

            return [];
        }
        // Export-Csv de PowerShell antepone un BOM a la primera celda; el BOM
        // va ANTES de la comilla de apertura, así que fgetcsv deja esa celda
        // como `"num_art"` con comillas literales. Se limpia BOM y comillas de
        // cada encabezado para poder ubicar las columnas por nombre.
        $cabecera = array_map(
            fn ($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c), " \t\r\n\""),
            $cabecera
        );

        $iNro = array_search('nroart', $cabecera, true);
        $iNum = array_search('num_art', $cabecera, true);
        if ($iNro === false || $iNum === false) {
            fclose($manejador);
            $this->warn('articulos.csv no tiene columnas nroart/num_art; solo se emparejará por nombre.');

            return [];
        }

        $mapa = [];
        while (($fila = fgetcsv($manejador)) !== false) {
            $nroart = trim((string) ($fila[$iNro] ?? ''));
            $numArt = (int) ($fila[$iNum] ?? 0);
            if ($nroart !== '' && $numArt > 0) {
                $mapa[$nroart] = $numArt;
            }
        }
        fclose($manejador);

        return $mapa;
    }

    /**
     * Nombre normalizado → ids de producto con ese nombre (puede haber varios).
     *
     * @return array<string,list<int>>
     */
    private function indexarPorNombre(): array
    {
        $indice = [];
        foreach (Producto::query()->get(['id', 'nombre']) as $producto) {
            $indice[self::normalizar((string) $producto->nombre)][] = (int) $producto->id;
        }

        return $indice;
    }

    /**
     * @param  array<string,int>  $nroartANumart
     * @param  array<int,int>  $numartAProducto
     * @param  array<string,list<int>>  $productosPorNombre
     * @return array{0:?int,1:?string}  [producto_id, via]
     */
    private function resolverProducto(
        string $codigo,
        string $descripcion,
        array $nroartANumart,
        array $numartAProducto,
        array $productosPorNombre
    ): array {
        $numArt = $codigo !== '' ? ($nroartANumart[$codigo] ?? null) : null;
        if ($numArt !== null && isset($numartAProducto[$numArt])) {
            return [$numartAProducto[$numArt], 'codigo'];
        }

        $candidatos = $productosPorNombre[self::normalizar($descripcion)] ?? [];
        if (count($candidatos) === 1) {
            return [$candidatos[0], 'nombre'];
        }

        return [null, null];
    }

    /**
     * @param  array<int,string>  $destino  producto_id => afectacion
     */
    private function aplicar(array $destino): int
    {
        if ($destino === []) {
            return 0;
        }

        return DB::transaction(function () use ($destino) {
            $cambiados = 0;
            // En trozos para no cargar miles de modelos a la vez. Se guarda con
            // Eloquent (no update masivo) para que el `saving` del modelo
            // mantenga el espejo `afecto_igv` y limpie base_legal en gravados.
            foreach (array_chunk($destino, 500, true) as $trozo) {
                $productos = Producto::query()->whereIn('id', array_keys($trozo))->get();
                foreach ($productos as $producto) {
                    $nuevo = $trozo[$producto->id];
                    if ($producto->tipo_afectacion_igv !== $nuevo) {
                        $producto->tipo_afectacion_igv = $nuevo;
                        $producto->save();
                        $cambiados++;
                    }
                }
            }

            return $cambiados;
        });
    }

    /**
     * @param  list<array<string,mixed>>  $conflictos
     */
    private function exportarConflictos(array $conflictos, string $rutaJson): string
    {
        $ruta = $this->option('salida') !== null
            ? (string) $this->option('salida')
            : dirname($rutaJson).'/afectacion-conflictos.csv';

        $manejador = fopen($ruta, 'w');
        if ($manejador === false) {
            return $ruta;
        }

        // BOM + separador ';' para que Excel en español lo abra en columnas.
        fwrite($manejador, "\xEF\xBB\xBF");
        $escribir = function (array $campos) use ($manejador): void {
            fwrite($manejador, implode(';', array_map(
                fn ($v) => '"'.str_replace('"', '""', (string) $v).'"',
                $campos
            ))."\r\n");
        };

        $escribir(['codigo_nroart', 'descripcion', 'afectacion_por_defecto', 'detalle_conteo', 'veces', 'producto_id', 'producto_nombre']);
        foreach ($conflictos as $c) {
            $escribir([
                $c['codigo'],
                $c['descripcion'],
                '10',
                $c['detalle_conteo'],
                $c['veces'],
                $c['producto_id'] ?? '',
                $c['producto_nombre'],
            ]);
        }
        fclose($manejador);

        return $ruta;
    }

    /** Mayúsculas, sin acentos y con espacios colapsados, para comparar nombres. */
    private static function normalizar(string $texto): string
    {
        $texto = mb_strtoupper(trim($texto));
        $texto = strtr($texto, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);

        return (string) preg_replace('/\s+/', ' ', $texto);
    }
}
