<?php

namespace App\Console\Commands;

use App\Models\Producto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga la equivalencia de SYSVGES (unidades por caja) en los productos.
 * ---------------------------------------------------------------------------
 * El importador trajo cada artículo con su stock y su precio por unidad
 * (`prevta`), pero no su columna `equiv`. Sin ella el POS solo ofrece "Unidad"
 * y no deja vender la caja: MAGNESOL NARANJA 5G X33 aparecía a S/ 33.00 la
 * unidad, que en realidad es el precio de la caja de 33 sobres.
 *
 * QUÉ ESCRIBE (solo con --aplicar; sin él simula y deja el informe)
 *  - venta_fraccionada = true y blisters_por_caja = equiv, sin blíster
 *    (unidades_por_blister vacío). Así InventarioService calcula la caja
 *    como `equiv` unidades y el precio de caja como precio × equiv, salvo que
 *    se configure uno propio.
 *  - Si el precio de la ficha es ≈ prevta × equiv (el de la caja guardado como
 *    si fuera de la unidad), pasa a precio_caja y la unidad vuelve a prevta.
 *
 * QUÉ NO TOCA
 *  - Productos que ya tienen fraccionamiento configurado a mano.
 *  - Artículos cuya unidad en SYSVGES no es UND (CAJA, FRASCO…): su stock ya
 *    se lleva en esa presentación y `equiv` significa otra cosa.
 *  - Precios que difieren de SYSVGES por otra razón: se informan, no se tocan.
 */
class CargarEquivalenciasSysvfarm extends Command
{
    protected $signature = 'legado:cargar-equivalencias
        {carpeta : Carpeta de una extracción con articulos.csv}
        {--aplicar : Escribe en la base; sin esto solo simula}';

    protected $description = 'Carga las unidades por caja (equiv) de SYSVGES para vender por unidad o por caja';

    public function handle(): int
    {
        $carpeta = rtrim((string) $this->argument('carpeta'), '/\\');
        $ruta = "{$carpeta}/articulos.csv";
        if (! is_readable($ruta)) {
            $this->error("No encuentro {$ruta}.");

            return self::FAILURE;
        }

        $mapeo = DB::table('legado_sysvfarm_mapeo')
            ->where('entidad', 'articulo')
            ->pluck('id_destino', 'id_legado')
            ->map(fn ($v) => (int) $v)
            ->all();

        $articulos = [];
        foreach ($this->leerCsv($ruta) as $a) {
            $equiv = (int) round((float) ($a['equiv'] ?? 0));
            $destino = $mapeo[(int) ($a['num_art'] ?? 0)] ?? null;
            if ($equiv > 1 && $destino !== null && strtoupper(trim($a['unidad'] ?? '')) === 'UND' && ($a['activo'] ?? '1') === '1') {
                $articulos[$destino] = ['equiv' => $equiv, 'prevta' => (float) ($a['prevta'] ?? 0), 'nomart' => $a['nomart'] ?? ''];
            }
        }

        $productos = Producto::whereIn('id', array_keys($articulos))->get()->keyBy('id');
        $filas = [];
        $cambios = [];

        foreach ($articulos as $id => $a) {
            $p = $productos->get($id);
            if ($p === null) {
                continue;
            }
            $precio = (float) $p->precio;
            $fila = ['id' => $id, 'nombre' => $p->nombre, 'equiv' => $a['equiv'], 'prevta' => $a['prevta'], 'precio_antes' => $precio,
                'precio_despues' => $precio, 'precio_caja' => '', 'accion' => '', 'detalle' => ''];

            if ($p->venta_fraccionada || $p->unidades_por_blister || $p->blisters_por_caja) {
                $fila['accion'] = 'omitido';
                $fila['detalle'] = 'ya tiene fraccionamiento configurado';
                $filas[] = $fila;
                continue;
            }

            $cambio = ['venta_fraccionada' => true, 'unidades_por_blister' => null, 'blisters_por_caja' => $a['equiv'], 'precio_blister' => null];
            $cajaComoUnidad = $a['prevta'] > 0 && $precio > $a['prevta'] * 2
                && abs($precio - $a['prevta'] * $a['equiv']) <= max(0.5, 0.15 * $a['prevta'] * $a['equiv']);

            if ($cajaComoUnidad) {
                $cambio['precio_caja'] = round($precio, 2);
                $cambio['precio'] = round($a['prevta'], 2);
                $fila['precio_despues'] = $cambio['precio'];
                $fila['precio_caja'] = $cambio['precio_caja'];
                $fila['accion'] = 'equivalencia + precio de caja corregido';
                $fila['detalle'] = 'el precio de la ficha era el de la caja';
            } else {
                $fila['precio_caja'] = round($precio * $a['equiv'], 2);
                $fila['accion'] = 'equivalencia';
                if ($a['prevta'] > 0 && abs($precio - $a['prevta']) > 0.011) {
                    $fila['detalle'] = 'precio distinto de SYSVGES (se deja como está)';
                }
            }

            $cambios[$id] = $cambio;
            $filas[] = $fila;
        }

        $this->escribirCsv("{$carpeta}/equivalencias.csv", array_keys($filas[0] ?? ['id' => '']), array_map('array_values', $filas));

        $porAccion = collect($filas)->countBy('accion');
        $this->table(['Acción', 'Productos'], $porAccion->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line("Informe: {$carpeta}/equivalencias.csv");

        if (! $this->option('aplicar')) {
            $this->warn('Simulación: no se escribió nada. Repite con --aplicar para guardar.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($cambios) {
            foreach ($cambios as $id => $cambio) {
                Producto::whereKey($id)->update($cambio + ['updated_at' => now()]);
            }
        });
        $this->info(count($cambios).' productos actualizados.');

        return self::SUCCESS;
    }

    /** @return list<array<string, string>> */
    private function leerCsv(string $ruta): array
    {
        $manejador = fopen($ruta, 'rb');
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
}
