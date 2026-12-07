<?php

namespace App\Http\Controllers;

use App\Models\Notificacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bandeja interna de avisos (campanita) de la cuenta en sesión.
 *
 * Ninguna ruta recibe `usuario_id`: siempre se opera sobre quien presenta el
 * token, así que no hay identificador que un cliente pueda cambiar para leer
 * los avisos de otro. Marcar como leída un aviso ajeno responde 404 y no 403:
 * no se confirma siquiera que ese aviso exista.
 */
class NotificacionController extends Controller
{
    private const LIMITE_POR_OMISION = 20;

    private const LIMITE_MAXIMO = 50;

    /**
     * GET /api/notificaciones?limite=20
     */
    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'limite' => ['nullable', 'integer', 'min:1', 'max:'.self::LIMITE_MAXIMO],
        ]);

        $usuarioId = (int) $request->user()->id;

        $avisos = Notificacion::query()
            ->de($usuarioId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit((int) ($datos['limite'] ?? self::LIMITE_POR_OMISION))
            ->get();

        return response()->json([
            'data' => $avisos->map(fn (Notificacion $n) => $n->comoArreglo())->values()->all(),
            'no_leidas' => $this->contarNoLeidas($usuarioId),
        ]);
    }

    /**
     * GET /api/notificaciones/no-leidas
     *
     * Ligera a propósito: la campanita la consulta cada cierto tiempo.
     */
    public function noLeidas(Request $request): JsonResponse
    {
        return response()->json([
            'no_leidas' => $this->contarNoLeidas((int) $request->user()->id),
        ]);
    }

    /**
     * PATCH /api/notificaciones/{id}/leida
     */
    public function marcarLeida(Request $request, int $id): JsonResponse
    {
        $usuarioId = (int) $request->user()->id;

        $aviso = Notificacion::query()->de($usuarioId)->whereKey($id)->first();

        if ($aviso === null) {
            return response()->json(['message' => 'Notificación no encontrada.'], 404);
        }

        if ($aviso->leida_en === null) {
            $aviso->forceFill(['leida_en' => now()])->save();
        }

        return response()->json([
            'ok' => true,
            'no_leidas' => $this->contarNoLeidas($usuarioId),
        ]);
    }

    /**
     * POST /api/notificaciones/leer-todas
     */
    public function leerTodas(Request $request): JsonResponse
    {
        Notificacion::query()
            ->de((int) $request->user()->id)
            ->noLeidas()
            ->update(['leida_en' => now(), 'updated_at' => now()]);

        return response()->json([
            'ok' => true,
            'no_leidas' => 0,
        ]);
    }

    private function contarNoLeidas(int $usuarioId): int
    {
        return Notificacion::query()->de($usuarioId)->noLeidas()->count();
    }
}
