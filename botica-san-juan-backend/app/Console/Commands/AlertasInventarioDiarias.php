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
 *
 * Se mantiene al día: el programador lo corre cada 30 minutos en horario de
 * atención. La primera pasada del día crea el aviso (y archiva como leído el
 * del día anterior, que ya no describe el inventario); las siguientes solo
 * reescriben sus cifras si cambiaron con ventas, compras o ajustes, sin
 * volver a marcarlo como no leído. Así la campanita nunca muestra un conteo
 * de la madrugada a media tarde, y si el servidor gratuito estaba dormido a
 * las 07:00 el aviso sale en la siguiente media hora en que despierte.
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
            $this->info('Inventario sin alertas: no se genera ni se actualiza el aviso.');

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

        $nivel = ($agotados > 0 || $vencidos > 0) ? Notificacion::NIVEL_CRITICO : Notificacion::NIVEL_AVISO;
        $datos = [
            'fecha' => $hoy->toDateString(),
            'stock_critico' => $stockCritico,
            'agotados' => $agotados,
            'por_vencer' => $porVencer,
            'vencidos' => $vencidos,
        ];
        $mensaje = ucfirst(implode('; ', $partes)).'. Corte de las '.now()->format('H:i').'.';
        $clave = 'stock_critico:'.$hoy->toDateString();

        $deHoy = Notificacion::query()
            ->where('tipo', Notificacion::TIPO_STOCK_CRITICO)
            ->where('clave_unica', $clave);

        if ((clone $deHoy)->exists()) {
            $anterior = (clone $deHoy)->value('datos');
            if ($anterior == $datos) {
                $this->info('Aviso de inventario sin cambios.');

                return self::SUCCESS;
            }

            /* Solo cifras, nivel y texto: leida_en y created_at se respetan. */
            (clone $deHoy)->update([
                'mensaje' => $mensaje,
                'nivel' => $nivel,
                'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
            $this->info('Aviso de inventario actualizado: '.implode('; ', $partes).'.');

            return self::SUCCESS;
        }

        /* El consolidado de días anteriores queda superado por el de hoy. */
        Notificacion::query()
            ->where('tipo', Notificacion::TIPO_STOCK_CRITICO)
            ->where('clave_unica', '<>', $clave)
            ->whereNull('leida_en')
            ->update(['leida_en' => now(), 'updated_at' => now()]);

        $notificador->aPersonal(
            Notificacion::TIPO_STOCK_CRITICO,
            'Alertas de inventario del día',
            $mensaje,
            '/admin/inventory/alerts',
            $nivel,
            $datos,
            $clave,
        );

        $this->info('Aviso de inventario generado: '.implode('; ', $partes).'.');

        return self::SUCCESS;
    }
}
