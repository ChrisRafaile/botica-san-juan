<?php

namespace App\Http\Controllers;

use App\Models\Lote;
use App\Models\Producto;
use App\Services\InventarioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Ajuste de stock desde la pantalla de Inventario.
 * ---------------------------------------------------------------------------
 * Antes la pantalla reescribía `productos.stock` con un PUT al producto: no
 * tocaba los lotes ni dejaba movimiento, y el stock dejaba de cuadrar con la
 * suma de sus lotes. Ahora el ajuste se reparte entre los lotes con
 * InventarioService::ajustar(), el mismo del mostrador, y cada lote tocado
 * deja su movimiento `ajuste` con el motivo y el usuario.
 *
 *  - Descontar: sale de los lotes en orden FEFO (el que vence antes, primero).
 *  - Sumar: entra al lote indicado o, si no se indica, al que vence más tarde.
 *    Un producto sin lotes no puede sumar aquí: el stock nuevo necesita su
 *    fecha de vencimiento, y eso se registra como compra o lote.
 */
class AjusteInventarioController extends Controller
{
    public function __construct(private readonly InventarioService $inventario)
    {
    }

    /** POST /api/inventario/productos/{producto}/ajustar */
    public function ajustar(Request $request, Producto $producto): JsonResponse
    {
        $datos = $request->validate([
            'diferencia' => ['required', 'integer', 'not_in:0', 'between:-100000,100000'],
            'motivo'     => ['required', 'string', 'min:5', 'max:255'],
            'lote_id'    => ['nullable', 'integer'],
        ]);

        $diferencia = (int) $datos['diferencia'];
        $usuarioId = $request->user()?->id;

        return DB::transaction(function () use ($producto, $datos, $diferencia, $usuarioId) {
            $producto = Producto::whereKey($producto->id)->lockForUpdate()->firstOrFail();
            $lotes = Lote::query()->delProducto($producto->id)->lockForUpdate()->ordenFefo()->get();

            if ($lotes->isEmpty()) {
                return response()->json([
                    'message' => 'El producto no tiene lotes. Registra el ingreso con su lote y fecha de vencimiento.',
                ], 422);
            }

            $tocados = [];

            if ($diferencia > 0) {
                $lote = isset($datos['lote_id'])
                    ? $lotes->firstWhere('id', (int) $datos['lote_id'])
                    : $lotes->sortByDesc(fn (Lote $l) => $l->fecha_vencimiento?->timestamp ?? PHP_INT_MAX)->first();

                if ($lote === null) {
                    return response()->json(['message' => 'El lote indicado no es de este producto.'], 422);
                }

                $this->inventario->ajustar($producto, $lote, (int) $lote->cantidad_actual + $diferencia, $datos['motivo'], $usuarioId);
                $tocados[] = ['lote_id' => $lote->id, 'codigo_lote' => $lote->codigo_lote, 'diferencia' => $diferencia];
            } else {
                $porSacar = -$diferencia;
                $disponible = (int) $lotes->sum('cantidad_actual');

                if ($porSacar > $disponible) {
                    return response()->json([
                        'message' => "Solo hay {$disponible} unidad(es) en lotes; no se pueden descontar {$porSacar}.",
                    ], 422);
                }

                foreach ($lotes as $lote) {
                    if ($porSacar === 0) {
                        break;
                    }
                    $saca = min($porSacar, (int) $lote->cantidad_actual);
                    if ($saca === 0) {
                        continue;
                    }
                    $producto->refresh();
                    $this->inventario->ajustar($producto, $lote, (int) $lote->cantidad_actual - $saca, $datos['motivo'], $usuarioId);
                    $tocados[] = ['lote_id' => $lote->id, 'codigo_lote' => $lote->codigo_lote, 'diferencia' => -$saca];
                    $porSacar -= $saca;
                }
            }

            return response()->json([
                'message' => 'Stock ajustado y registrado.',
                'data'    => [
                    'producto_id' => $producto->id,
                    'stock'       => (int) $producto->fresh()->stock,
                    'lotes'       => $tocados,
                ],
            ]);
        });
    }
}
