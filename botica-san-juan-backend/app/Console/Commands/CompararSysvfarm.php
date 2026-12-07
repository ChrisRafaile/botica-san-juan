<?php

namespace App\Console\Commands;

use App\Models\Producto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Compara una extracción de SYSVGES con la base actual. SOLO LEE.
 * ---------------------------------------------------------------------------
 * Antes del corte final hay que saber qué cambió en el sistema anterior desde
 * la importación: productos dados de alta después, stock que se movió con las
 * ventas de mostrador, códigos de barras que aquí faltan y precios que el
 * dueño cambió. Este comando lo dice sin tocar nada; la sincronización la
 * hace después `legado:importar-sysvfarm` (que también simula por defecto).
 *
 * Lee `articulos.csv` de la carpeta (el que generan scripts/extraer-sysvfarm.ps1
 * y la auditoría por SSH) y escribe `comparacion.csv` en la misma carpeta.
 */
class CompararSysvfarm extends Command
{
    protected $signature = 'legado:comparar-sysvfarm
        {carpeta : Carpeta con articulos.csv extraído de SYSVGES}';

    protected $description = 'Compara catálogo, stock, códigos de barras y precios de SYSVGES con la base actual (solo lectura)';

    public function handle(): int
    {
        $carpeta = rtrim((string) $this->argument('carpeta'), '/\\');
        $ruta = "{$carpeta}/articulos.csv";
        if (! is_file($ruta)) {
            $this->error("No existe {$ruta}.");

            return self::FAILURE;
        }

        $articulos = $this->leerCsv($ruta);
        $mapeo = DB::table('legado_sysvfarm_mapeo')->where('entidad', 'articulo')->pluck('id_destino', 'id_legado');
        $productos = Producto::query()->get(['id', 'nombre', 'codigo_barras', 'precio', 'stock'])->keyBy('id');
        $lotes = DB::table('lotes')->where('estado', 'activo')
            ->groupBy('producto_id')->select('producto_id', DB::raw('SUM(cantidad_actual) AS unidades'))
            ->pluck('unidades', 'producto_id');
        $porBarras = Producto::query()->whereNotNull('codigo_barras')->pluck('id', 'codigo_barras');

        $filas = [];

        foreach ($articulos as $a) {
            $numArt = (int) $a['num_art'];
            $nombre = trim($a['nomart'] ?? '');
            $codbar = trim($a['codbar'] ?? '');
            $stockLegado = (int) round((float) str_replace(',', '.', $a['stock'] ?? '0'));
            $precioLegado = round((float) str_replace(',', '.', $a['prevta'] ?? '0'), 2);
            $activo = ($a['activo'] ?? '1') !== '0';

            $id = $mapeo[$numArt] ?? null;
            if ($id === null) {
                if ($activo && ($stockLegado > 0 || $precioLegado > 0)) {
                    $existente = $codbar !== '' ? ($porBarras[$codbar] ?? null) : null;
                    $filas[] = ['nuevo_en_legado', $numArt, $nombre, $existente, $stockLegado, '', $codbar, '',
                        $existente ? 'su código de barras ya está en el producto '.$existente : 'no se importó: alta posterior o sin datos'];
                }

                continue;
            }

            $p = $productos[$id] ?? null;
            if (! $p) {
                $filas[] = ['producto_borrado', $numArt, $nombre, $id, $stockLegado, '', $codbar, '', 'el mapeo apunta a un producto que ya no existe'];

                continue;
            }

            $stockAqui = (int) ($lotes[$id] ?? 0);
            if ($stockAqui !== $stockLegado) {
                $filas[] = ['stock_distinto', $numArt, $nombre, $id, $stockLegado, $stockAqui, $codbar, $p->codigo_barras,
                    sprintf('diferencia %+d (SYSVGES − lotes activos)', $stockLegado - $stockAqui)];
            }
            if ($codbar !== '' && trim((string) $p->codigo_barras) === '') {
                $filas[] = ['falta_codigo_barras', $numArt, $nombre, $id, '', '', $codbar, '',
                    isset($porBarras[$codbar]) ? 'el código ya lo tiene el producto '.$porBarras[$codbar] : 'se puede asignar'];
            } elseif ($codbar !== '' && trim((string) $p->codigo_barras) !== $codbar) {
                $filas[] = ['codigo_distinto', $numArt, $nombre, $id, '', '', $codbar, $p->codigo_barras, 'revisar a mano'];
            }
            if ($precioLegado > 0 && abs($precioLegado - (float) $p->precio) >= 0.01) {
                $filas[] = ['precio_distinto', $numArt, $nombre, $id, '', '', '', '',
                    sprintf('SYSVGES %.2f · aquí %.2f', $precioLegado, (float) $p->precio)];
            }
        }

        $salida = "{$carpeta}/comparacion.csv";
        $f = fopen($salida, 'wb');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['tipo', 'num_art', 'nombre', 'producto_id', 'stock_sysvges', 'stock_aqui', 'codbar_sysvges', 'codbar_aqui', 'detalle'], ',', '"', '');
        foreach ($filas as $fila) {
            fputcsv($f, $fila, ',', '"', '');
        }
        fclose($f);

        /* Se cuenta al final, sobre las filas ya armadas. Una arrow function
           definida antes del bucle copiaba `$filas` vacío y la tabla salía
           siempre en cero aunque comparacion.csv tuviera miles de filas. */
        $conteo = array_count_values(array_column($filas, 0));
        $cuenta = fn (string $tipo): int => $conteo[$tipo] ?? 0;

        $this->info('Artículos en SYSVGES: '.count($articulos).' · emparejados: '.count($mapeo));
        $this->table(['Diferencia', 'Filas'], array_map(fn ($t) => [$t, $cuenta($t)],
            ['nuevo_en_legado', 'stock_distinto', 'falta_codigo_barras', 'codigo_distinto', 'precio_distinto', 'producto_borrado']));
        $this->line("Detalle: {$salida}");
        $this->line('No se escribió nada en la base.');

        return self::SUCCESS;
    }

    /** @return list<array<string,string>> */
    private function leerCsv(string $ruta): array
    {
        $manejador = fopen($ruta, 'rb');
        if (fread($manejador, 3) !== "\xEF\xBB\xBF") {
            rewind($manejador);
        }
        $cabecera = array_map(fn ($c) => strtolower(trim((string) $c)), fgetcsv($manejador, null, ',', '"', '') ?: []);
        $filas = [];
        while (($valores = fgetcsv($manejador, null, ',', '"', '')) !== false) {
            if ($valores === [null] || ! $cabecera) {
                continue;
            }
            $filas[] = array_combine($cabecera, array_map(fn ($v) => (string) $v, array_pad($valores, count($cabecera), '')));
        }
        fclose($manejador);

        return $filas;
    }
}
