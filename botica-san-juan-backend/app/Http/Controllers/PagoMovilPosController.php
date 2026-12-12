<?php

namespace App\Http\Controllers;

use App\Models\NotificacionPagoMovil;
use Illuminate\Http\JsonResponse;

/**
 * Lo que la caja ve de los avisos de Yape y Plin.
 *
 * La caja pregunta cada pocos segundos mientras está abierta. Solo se le dan
 * los pendientes de la ventana configurada (15 minutos por defecto): un pago
 * de hace una hora ya no corresponde al cliente que está delante.
 *
 * La vinculación con la venta no está aquí sino en el cobro mismo
 * (`POST /api/pos/ventas`, campo `pagos.*.notificacion_id`), para que venta y
 * vínculo entren o se reviertan juntos en la misma transacción.
 */
class PagoMovilPosController extends Controller
{
    public function recientes(): JsonResponse
    {
        $minutos = max(1, (int) config('services.pagos_moviles.ventana_minutos', 15));
        $ahora   = now();

        $avisos = NotificacionPagoMovil::query()
            ->recientes($minutos)
            ->limit(20)
            ->get()
            ->map(fn (NotificacionPagoMovil $n) => [
                'id'                     => $n->id,
                'billetera'              => $n->billetera,
                'monto'                  => (float) $n->monto,
                'remitente'              => $n->remitente,
                'codigo_seguridad'       => $n->codigo_seguridad,
                'recibido_en'            => $n->recibido_en?->toIso8601String(),
                'segundos_transcurridos' => max(0, (int) $n->recibido_en?->diffInSeconds($ahora, true)),
            ]);

        return response()->json([
            'data'            => $avisos,
            'ventana_minutos' => $minutos,
        ]);
    }

    /**
     * Quita un aviso de la lista de la caja (p. ej., un pago de prueba o uno
     * que no corresponde a una venta). No borra la fila: queda como descartado.
     */
    public function descartar(string $notificacion): JsonResponse
    {
        $aviso = NotificacionPagoMovil::findOrFail($notificacion);

        if ($aviso->estado !== NotificacionPagoMovil::PENDIENTE) {
            return response()->json([
                'message' => 'Ese pago ya no está pendiente.',
            ], 409);
        }

        $aviso->update(['estado' => NotificacionPagoMovil::DESCARTADO]);

        return response()->json(['id' => $aviso->id, 'estado' => $aviso->estado]);
    }
}
