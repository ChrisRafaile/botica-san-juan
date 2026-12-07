<?php

namespace App\Console\Commands;

use App\Models\Lote;
use App\Models\Notificacion;
use App\Models\Producto;
use App\Services\AlertaVencimientoService;
use App\Services\Notificaciones\Notificador;
use Illuminate\Console\Command;

/**
 * Aviso diario consolidado de inventario para el personal.
 * ---------------------------------------------------------------------------
 * UNO al día, no uno por producto: con un catálogo de más de mil productos,
 * un aviso por cada quiebre de stock convertiría la campanita en ruido y nadie
 * la volvería a mirar. El aviso resume cuántos productos están en o por debajo
 * de su stock mínimo y cuántos lotes con existencias vencen en menos de 30
 * días (o ya vencieron), y enlaza a la pantalla de alertas.
 *
 * La `clave_unica` lleva la fecha: correrlo dos veces el mismo día —el
 * programador más una ejecución a mano— no duplica el aviso.
 */
class AlertasInventarioDiarias extends Command
{
    protected $signature = 'notificaciones:alertas-inventario';

    protected $description = 'Genera el aviso diario consolidado de stock crítico y lotes por vencer para el personal';

    private const DIAS_POR_VENCER = 30;

    public function handle(Notificador $notificador): int
    {
        $hoy = now()->startOfDay();

        $stockCritico = Producto::query()
            ->whereColumn('stock', '<=', 'stock_minimo')
            ->count();

        $agotados = Producto::query()->where('stock', '<=', 0)->count();

        $lotes = Lote::query()
            ->where('cantidad_actual', '>', 0)
            ->whereIn('estado', AlertaVencimientoService::ESTADOS_CON_EXISTENCIA)
            ->whereNotNull('fecha_vencimiento')
            ->where('fecha_vencimiento', '<', $hoy->copy()->addDays(self::DIAS_POR_VENCER))
            ->get(['id', 'fecha_vencimiento']);

        $vencidos = $lotes->filter(fn (Lote $l) => $l->fecha_vencimiento->lt($hoy))->count();
        $porVencer = $lotes->count() - $vencidos;

        if ($stockCritico === 0 && $lotes->isEmpty()) {
            $this->info('Inventario sin alertas hoy: no se genera aviso.');

            return self::SUCCESS;
        }

        $partes = [];
        if ($stockCritico > 0) {
            $partes[] = "{$stockCritico} producto(s) en o por debajo del stock mínimo"
                .($agotados > 0 ? " ({$agotados} agotado(s))" : '');
        }
        if ($porVencer > 0) {
            $partes[] = "{$porVencer} lote(s) vencen en menos de ".self::DIAS_POR_VENCER.' días';
        }
        if ($vencidos > 0) {
            $partes[] = "{$vencidos} lote(s) vencido(s) con existencias";
        }

        $notificador->aPersonal(
            Notificacion::TIPO_STOCK_CRITICO,
            'Alertas de inventario del día',
            ucfirst(implode('; ', $partes)).'.',
            '/admin/inventory/alerts',
            ($agotados > 0 || $vencidos > 0) ? Notificacion::NIVEL_CRITICO : Notificacion::NIVEL_AVISO,
            [
                'fecha' => $hoy->toDateString(),
                'stock_critico' => $stockCritico,
                'agotados' => $agotados,
                'por_vencer' => $porVencer,
                'vencidos' => $vencidos,
            ],
            'stock_critico:'.$hoy->toDateString(),
        );

        $this->info('Aviso de inventario generado: '.implode('; ', $partes).'.');

        return self::SUCCESS;
    }
}
