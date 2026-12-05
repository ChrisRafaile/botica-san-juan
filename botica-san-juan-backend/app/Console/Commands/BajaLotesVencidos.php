<?php

namespace App\Console\Commands;

use App\Models\Lote;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\InventarioService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Da de baja, con asiento en el libro, los lotes vencidos que aún tienen stock.
 *
 * Cada lote pasa a cero a través de InventarioService::ajustar(): queda un
 * MovimientoStock de tipo `ajuste` con motivo y usuario, y productos.stock baja
 * en la misma transacción. Nada se borra.
 *
 * Por qué hace falta: la venta ya excluye lo vencido (FEFO), pero
 * productos.stock lo seguía contando, y el catálogo ofrecía unidades que no se
 * pueden vender.
 *
 *   php artisan inventario:baja-vencidos                  (simulación, no escribe)
 *   php artisan inventario:baja-vencidos --usuario=1 --aplicar
 */
class BajaLotesVencidos extends Command
{
    protected $signature = 'inventario:baja-vencidos
                            {--usuario= : Id del administrador al que se atribuye la baja}
                            {--motivo=Regularización inicial de lotes vencidos importados de SYSVGES : Motivo del ajuste}
                            {--aplicar : Sin esto solo simula}';

    protected $description = 'Deja en cero, con movimiento auditado, los lotes vencidos que aún tienen stock';

    public function handle(InventarioService $inventario): int
    {
        $motivo = trim((string) $this->option('motivo'));
        $aplicar = (bool) $this->option('aplicar');

        $usuario = Usuario::find($this->option('usuario'));
        if ($aplicar && ($usuario === null || $usuario->rol !== 'administrador')) {
            $this->error('--usuario debe ser el id de un administrador.');

            return self::FAILURE;
        }

        $vencidos = fn () => Lote::query()
            ->whereNotNull('fecha_vencimiento')
            ->whereDate('fecha_vencimiento', '<', now()->startOfDay())
            ->where('cantidad_actual', '>', 0);

        $lotes = $vencidos()->orderBy('producto_id')->orderBy('id')->get();
        $this->info(sprintf(
            '%d lotes vencidos con stock, %d unidades, %d productos.',
            $lotes->count(),
            $lotes->sum('cantidad_actual'),
            $lotes->pluck('producto_id')->unique()->count(),
        ));

        if (! $aplicar) {
            $this->warn('Simulación: no se escribió nada. Repite con --usuario=<id> --aplicar.');

            return self::SUCCESS;
        }

        /* Una sola transacción: o quedan los 117 asientos o ninguno. */
        $resultado = DB::transaction(function () use ($vencidos, $inventario, $motivo, $usuario) {
            $lotes = $vencidos()->orderBy('producto_id')->orderBy('id')->lockForUpdate()->get();
            $unidades = 0;

            foreach ($lotes as $lote) {
                // Se relee el producto en cada lote: dos lotes del mismo producto
                // deben encadenar stock_anterior → stock_posterior en el libro.
                $producto = Producto::query()->lockForUpdate()->findOrFail($lote->producto_id);
                $unidades += (int) $lote->cantidad_actual;
                $inventario->ajustar($producto, $lote, 0, $motivo, $usuario->id);
            }

            return ['lotes' => $lotes->count(), 'unidades' => $unidades];
        });

        $this->info(sprintf('Baja aplicada: %d lotes, %d unidades, usuario %d.', $resultado['lotes'], $resultado['unidades'], $usuario->id));

        $descuadrados = DB::table('productos as p')
            ->whereRaw('p.stock <> COALESCE((SELECT SUM(l.cantidad_actual) FROM lotes l WHERE l.producto_id = p.id), 0)')
            ->count();
        $this->line("Productos con stock distinto de la suma de lotes: {$descuadrados}");

        return $descuadrados === 0 ? self::SUCCESS : self::FAILURE;
    }
}
