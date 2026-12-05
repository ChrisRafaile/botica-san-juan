<?php

namespace App\Console\Commands;

use App\Models\Producto;
use App\Services\Catalogo\Imagenes\BuscadorImagenesProductos;
use App\Services\Catalogo\Imagenes\ValidadorCodigoBarras;
use Illuminate\Console\Command;
use Throwable;

/**
 * Busca y optimiza imágenes de productos sin foto usando su código de barras
 * (EAN-8 / EAN-13 / GTIN) en fuentes abiertas (Open Food Facts, Open Products
 * Facts y UPCitemdb).
 *
 * Guarda cada foto como WebP (< 80 KB, máx. 600x600 px) en el disco por defecto
 * (`config('filesystems.default')`) bajo `productos/{codigo_barras}.webp`.
 */
class BuscarImagenesProductos extends Command
{
    protected $signature = 'catalogo:buscar-imagenes
        {--limite=50 : Cantidad máxima de productos con código de barras válido a procesar}
        {--solo-con-stock : Procesar únicamente productos con stock mayor a 0}
        {--dry-run : Simula la búsqueda sin guardar archivos ni actualizar la base de datos}';

    protected $description = 'Enriquece productos sin imagen buscando por código de barras en fuentes abiertas y guardando WebP optimizado';

    public function handle(BuscadorImagenesProductos $buscador): int
    {
        $limiteCrudo = $this->option('limite');
        if (! is_numeric($limiteCrudo) || (int) $limiteCrudo <= 0) {
            $this->error('La opción --limite debe ser un número entero mayor a 0.');

            return self::FAILURE;
        }

        $limite = (int) $limiteCrudo;
        $soloConStock = (bool) $this->option('solo-con-stock');
        $dryRun = (bool) $this->option('dry-run');

        if ($this->laravel->runningUnitTests()) {
            $buscador->conPausaMs(0);
        }

        $consulta = Producto::query()
            ->select(['id', 'nombre', 'codigo_barras', 'stock', 'imagen'])
            ->where(function ($q): void {
                $q->whereNull('imagen')
                    ->orWhereRaw("trim(imagen) = ''")
                    ->orWhereRaw('lower(trim(imagen)) = ?', [PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO]);
            })
            ->whereNotNull('codigo_barras')
            ->whereRaw("trim(codigo_barras) <> ''");

        if ($soloConStock) {
            $consulta->where('stock', '>', 0);
        }

        $consulta
            ->orderByRaw('CASE WHEN stock > 0 THEN 0 ELSE 1 END')
            ->orderByDesc('stock')
            ->orderBy('id');

        $contadores = [
            'procesados' => 0,
            'actualizados' => 0,
            'sin_imagen' => 0,
            'codigo_invalido' => 0,
            'errores' => 0,
        ];

        $prefijo = $dryRun ? '[Simulación] ' : '';

        foreach ($consulta->cursor() as $producto) {
            if ($contadores['procesados'] >= $limite) {
                break;
            }

            $codigo = ValidadorCodigoBarras::normalizar($producto->codigo_barras);
            if ($codigo === null) {
                $contadores['codigo_invalido']++;

                continue;
            }

            $contadores['procesados']++;

            try {
                $resultado = $buscador->enriquecerProducto($producto, $dryRun);
            } catch (Throwable $e) {
                $contadores['errores']++;
                $this->warn("{$prefijo}[ERROR] #{$producto->id} {$producto->nombre} ({$codigo}): {$e->getMessage()}");

                continue;
            }

            if ($resultado['encontrada']) {
                $contadores['actualizados']++;
                $kb = number_format($resultado['bytes'] / 1024, 1);
                $this->line(
                    "{$prefijo}[OK] #{$producto->id} {$producto->nombre} ({$codigo}) -> " .
                    "{$resultado['fuente']} | {$resultado['ancho']}x{$resultado['alto']} | {$kb} KB | {$resultado['ruta_disco']}"
                );
            } else {
                $contadores['sin_imagen']++;
            }
        }

        $this->info(
            "{$prefijo}Procesados: {$contadores['procesados']} | " .
            ($dryRun ? 'Encontradas: ' : 'Actualizados: ') . "{$contadores['actualizados']} | " .
            "Sin imagen: {$contadores['sin_imagen']} | " .
            "Códigos inválidos omitidos: {$contadores['codigo_invalido']} | " .
            "Errores: {$contadores['errores']}"
        );

        return self::SUCCESS;
    }
}
