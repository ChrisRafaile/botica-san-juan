<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\Lote;
use App\Models\MovimientoStock;
use App\Models\Pedido;
use App\Models\Producto;
use App\Services\AlertaVencimientoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Visor de lotes actuales e historial de movimientos (Kardex) de un producto.
 *
 * GET /api/inventario/productos/{producto}/kardex
 */
class KardexProductoController extends Controller
{
    private const LIMITE_MOVIMIENTOS_DEFECTO = 200;
    private const LIMITE_MOVIMIENTOS_MAXIMO = 500;

    public function show(Request $request, Producto $producto): JsonResponse
    {
        $datos = $request->validate([
            'incluir_agotados' => ['nullable', 'boolean'],
            'limit'            => ['nullable', 'integer', 'min:1', 'max:'.self::LIMITE_MOVIMIENTOS_MAXIMO],
        ]);

        $incluirAgotados = (bool) ($datos['incluir_agotados'] ?? false);
        $limite = (int) ($datos['limit'] ?? self::LIMITE_MOVIMIENTOS_DEFECTO);

        $lotesQuery = Lote::query()
            ->delProducto($producto->id)
            ->ordenFefo();

        if (! $incluirAgotados) {
            $lotesQuery
                ->where('cantidad_actual', '>', 0)
                ->whereIn('estado', AlertaVencimientoService::ESTADOS_CON_EXISTENCIA);
        }

        $lotes = $lotesQuery->get()->map(function (Lote $lote) {
            $dias = $lote->diasParaVencer();
            [$estadoEtiqueta, $estadoCodigo] = $this->clasificarEstadoLote($lote, $dias);

            return [
                'id'                => $lote->id,
                'numero_lote'       => $lote->codigo_lote,
                'codigo_lote'       => $lote->codigo_lote,
                'fecha_vencimiento' => $lote->fecha_vencimiento?->toDateString(),
                'dias_para_vencer'  => $dias,
                'stock_disponible'  => (int) $lote->cantidad_actual,
                'cantidad_actual'   => (int) $lote->cantidad_actual,
                'cantidad_inicial'  => (int) $lote->cantidad_inicial,
                'costo_unitario'    => $lote->costo_unitario !== null ? round((float) $lote->costo_unitario, 4) : null,
                'estado'            => $estadoEtiqueta,
                'estado_codigo'     => $estadoCodigo,
            ];
        })->values()->all();

        $movimientosRaw = MovimientoStock::query()
            ->where('producto_id', $producto->id)
            ->with(['lote:id,codigo_lote', 'usuario:id,nombre'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limite)
            ->get();

        $compraIds = $movimientosRaw
            ->where('referencia_tipo', 'compra')
            ->pluck('referencia_id')
            ->filter()
            ->unique()
            ->values();

        $compras = $compraIds->isEmpty()
            ? collect()
            : Compra::query()
                ->whereIn('id', $compraIds)
                ->get(['id', 'numero_compra', 'numero_factura'])
                ->keyBy('id');

        $pedidoIds = $movimientosRaw
            ->filter(fn (MovimientoStock $m) => in_array($m->referencia_tipo, ['pedido', 'venta'], true))
            ->pluck('referencia_id')
            ->filter()
            ->unique()
            ->values();

        $pedidos = $pedidoIds->isEmpty()
            ? collect()
            : Pedido::query()
                ->with('comprobanteElectronico:id,pedido_id,tipo_comprobante,serie,numero')
                ->whereIn('id', $pedidoIds)
                ->get(['id', 'nota_venta_numero'])
                ->keyBy('id');

        $movimientos = $movimientosRaw->map(function (MovimientoStock $mov) use ($compras, $pedidos) {
            $referencia = $this->resolverReferencia($mov, $compras, $pedidos);
            $motivo = filled($mov->motivo) ? trim((string) $mov->motivo) : $referencia;

            return [
                'id'              => $mov->id,
                'fecha_hora'      => $mov->created_at?->timezone('America/Lima')->toIso8601String(),
                'tipo'            => $mov->tipo,
                'tipo_etiqueta'   => $this->etiquetaTipo($mov->tipo),
                'lote_id'         => $mov->lote_id,
                'numero_lote'     => $mov->lote?->codigo_lote,
                'codigo_lote'     => $mov->lote?->codigo_lote,
                'cantidad'        => (int) $mov->cantidad,
                'stock_anterior'  => (int) $mov->stock_anterior,
                'stock_posterior' => (int) $mov->stock_posterior,
                'referencia'      => $referencia,
                'motivo'          => $motivo,
                'referencia_tipo' => $mov->referencia_tipo,
                'referencia_id'   => $mov->referencia_id,
                'usuario'         => $mov->usuario?->nombre ?? 'Sistema',
            ];
        })->values()->all();

        return response()->json([
            'producto' => [
                'id'            => $producto->id,
                'nombre'        => $producto->nombre,
                'concentracion' => $producto->concentracion,
                'presentacion'  => $producto->presentacion,
                'laboratorio'   => $producto->laboratorio,
                'codigo_barras' => $producto->codigo_barras,
                'stock'         => (int) $producto->stock,
            ],
            'lotes'       => $lotes,
            'movimientos' => $movimientos,
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function clasificarEstadoLote(Lote $lote, ?int $dias): array
    {
        if ($lote->estado === 'vencido' || ($dias !== null && $dias < 0)) {
            return ['Vencido', 'vencido'];
        }

        if ($dias !== null && $dias <= AlertaVencimientoService::DIAS_POR_VENCER) {
            return ['Próximo a vencer', 'proximo_a_vencer'];
        }

        return ['Vigente', 'vigente'];
    }

    private function etiquetaTipo(?string $tipo): string
    {
        return match ($tipo) {
            'compra'      => 'Compra',
            'venta'       => 'Venta',
            'ajuste'      => 'Ajuste',
            'devolucion'  => 'Devolución',
            'vencimiento' => 'Vencimiento',
            'entrada'     => 'Entrada',
            'salida'      => 'Salida',
            default       => ucfirst((string) ($tipo ?: 'Movimiento')),
        };
    }

    private function resolverReferencia(MovimientoStock $mov, $compras, $pedidos): string
    {
        if ($mov->referencia_tipo === 'compra' && $mov->referencia_id !== null) {
            /** @var Compra|null $compra */
            $compra = $compras->get($mov->referencia_id);
            if ($compra !== null) {
                if (filled($compra->numero_factura)) {
                    return 'Factura '.trim((string) $compra->numero_factura);
                }
                if (filled($compra->numero_compra)) {
                    return 'Compra '.trim((string) $compra->numero_compra);
                }
            }

            return "Compra #{$mov->referencia_id}";
        }

        if (in_array($mov->referencia_tipo, ['pedido', 'venta'], true) && $mov->referencia_id !== null) {
            /** @var Pedido|null $pedido */
            $pedido = $pedidos->get($mov->referencia_id);
            if ($pedido !== null) {
                $comp = $pedido->comprobanteElectronico;
                if ($comp !== null) {
                    $tipoLabel = match ($comp->tipo_comprobante) {
                        'factura'      => 'Factura',
                        'boleta'       => 'Boleta',
                        'nota_credito' => 'Nota de crédito',
                        'nota_debito'  => 'Nota de débito',
                        default        => ucfirst((string) $comp->tipo_comprobante),
                    };
                    $correlativo = str_pad((string) $comp->numero, 8, '0', STR_PAD_LEFT);

                    return "{$tipoLabel} {$comp->serie}-{$correlativo}";
                }

                if ($pedido->nota_venta_numero !== null) {
                    return 'Nota de venta NV-'.str_pad((string) $pedido->nota_venta_numero, 6, '0', STR_PAD_LEFT);
                }
            }

            return "Pedido #{$mov->referencia_id}";
        }

        if (filled($mov->motivo)) {
            return trim((string) $mov->motivo);
        }

        return match ($mov->tipo) {
            'compra'      => 'Ingreso por compra',
            'venta'       => 'Salida por venta',
            'ajuste'      => 'Ajuste de inventario',
            'devolucion'  => 'Devolución',
            'vencimiento' => 'Baja por vencimiento',
            default       => $this->etiquetaTipo($mov->tipo),
        };
    }
}
