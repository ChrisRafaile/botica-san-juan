<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\Producto;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Compras registradas a partir de la factura del proveedor.
 * ---------------------------------------------------------------------------
 * Cada ítem se digita como viene en la factura: 1 caja a S/ 42.00 con 5 % de
 * descuento, y cuántas unidades trae la caja (factor 28). De ahí salen:
 *
 *   unidades       = cantidad × factor                   → lo que entra al stock
 *   neto           = cantidad × costo × (1 − descuento)
 *   valor / igv    = neto separado en base e IGV, según la cabecera diga que
 *                    los costos vienen con IGV o sin él. Un producto exonerado
 *                    o inafecto no lleva IGV aunque la factura sea "sin IGV".
 *   importe        = valor + igv                         → lo que se paga
 *   costo base     = importe / unidades                  → costo de cada unidad
 *
 * Sobre la suma de las líneas, la cabecera aplica como en SYSVGES:
 *   descuento global  por % o en soles          → baja lo que se paga
 *   percepción        % sobre lo neto           → se paga, pero no es costo
 *   flete             en soles                  → se paga y sí es costo
 *   total             = líneas − descuento + percepción + flete
 * El descuento y el flete se reparten en el costo base de cada unidad (lo que
 * de verdad costó tenerla en la botica); la percepción no, porque es un
 * adelanto del IGV que se recupera.
 *
 * Mientras la compra es borrador solo se guarda. Al recibirla, cada ítem entra
 * al inventario con InventarioService::ingresar(): suma al lote del mismo
 * código o lo crea, con su vencimiento y costo, y deja el movimiento `compra`
 * vinculado a la compra y a su número de factura. La recepción ocurre una sola
 * vez (`recibida_en`), así que repetir la petición no duplica el stock.
 */
class CompraService
{
    public function __construct(
        private readonly InventarioService $inventario,
        private readonly DatosFiscales $fiscales,
    ) {
    }

    /**
     * Crea o actualiza la compra con sus ítems y, si el estado pedido es
     * `recibida`, la recibe en el mismo paso.
     *
     * @param  array<string, mixed>  $datos  validados por CompraController
     */
    public function guardar(array $datos, ?Compra $compra, ?int $usuarioId): Compra
    {
        return DB::transaction(function () use ($datos, $compra, $usuarioId) {
            $estadoPedido = $datos['estado'] ?? ($compra?->estado ?? 'borrador');
            $items = $datos['items'] ?? null;

            if ($compra !== null && ! $compra->editable()) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se puede editar una compra en borrador. Esta ya está '.$compra->estado.'.',
                ]);
            }

            $cabecera = collect($datos)->only([
                'proveedor_id', 'numero_compra', 'tipo_documento', 'numero_factura', 'guia_remision', 'fecha_compra',
                'fecha_ingreso', 'fecha_vencimiento_pago', 'condicion_pago', 'precios_incluyen_igv', 'observaciones', 'total',
                'descuento_tipo', 'descuento_valor', 'percepcion_pct', 'flete',
            ])->all();
            /* Columnas NOT NULL con valor por defecto: vacías (null) no se
               escriben, así una compra nueva toma el default de la tabla y una
               editada conserva el que tenía. */
            foreach (['tipo_documento', 'condicion_pago', 'descuento_tipo', 'descuento_valor', 'percepcion_pct', 'flete', 'precios_incluyen_igv', 'total'] as $campo) {
                if (array_key_exists($campo, $cabecera) && $cabecera[$campo] === null) {
                    unset($cabecera[$campo]);
                }
            }
            /* La recepción la hace recibir(): aquí la compra queda en borrador
               (o anulada) para que el stock entre una sola vez. */
            $cabecera['estado'] = $estadoPedido === 'recibida' ? 'borrador' : $estadoPedido;

            if ($compra === null) {
                $cabecera['numero_compra'] = trim((string) ($cabecera['numero_compra'] ?? '')) ?: $this->siguienteNumero();
                $cabecera['total'] ??= 0;
                $compra = Compra::create($cabecera);
            } else {
                $compra->fill($cabecera)->save();
            }

            if (is_array($items)) {
                $this->reemplazarItems($compra, $items);
            }
            if (is_array($items) || $compra->detalles()->exists()) {
                $this->recalcularTotales($compra);
            }

            if ($estadoPedido === 'recibida') {
                $this->recibir($compra, $usuarioId);
            }

            return $compra->fresh(['proveedor:id,nombre,ruc', 'detalles.producto']);
        });
    }

    /** Ingresa al inventario los ítems de una compra en borrador. */
    public function recibir(Compra $compra, ?int $usuarioId): Compra
    {
        return DB::transaction(function () use ($compra, $usuarioId) {
            $compra = Compra::whereKey($compra->id)->lockForUpdate()->firstOrFail();

            if ($compra->recibida_en !== null || $compra->estado === 'recibida') {
                throw ValidationException::withMessages(['estado' => 'Esta compra ya fue recibida.']);
            }
            if ($compra->estado === 'anulada') {
                throw ValidationException::withMessages(['estado' => 'Una compra anulada no se puede recibir.']);
            }

            $detalles = $compra->detalles()->with('producto')->get();
            if ($detalles->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Agrega al menos un producto antes de recibir la compra.']);
            }

            $documento = $compra->numero_factura ?: $compra->numero_compra;
            $proveedor = $compra->proveedor?->nombre;
            $motivo = trim("Factura {$documento}".($proveedor ? " · {$proveedor}" : ''));

            foreach ($detalles as $detalle) {
                $producto = Producto::whereKey($detalle->producto_id)->lockForUpdate()->firstOrFail();

                $lote = $this->inventario->ingresar(
                    producto: $producto,
                    unidades: $detalle->unidades,
                    codigoLote: $detalle->codigo_lote ?: 'SIN-LOTE-'.$documento,
                    fechaVencimiento: $detalle->fecha_vencimiento?->toDateString(),
                    costoUnitario: (float) $detalle->costo_unitario_base,
                    compraId: $compra->id,
                    usuarioId: $usuarioId,
                    tipoMovimiento: 'compra',
                    motivo: mb_substr($motivo, 0, 255),
                );
                $detalle->lote_id = $lote->id;
                $detalle->save();

                if ($detalle->precio_venta !== null && (float) $detalle->precio_venta > 0
                    && round((float) $detalle->precio_venta, 2) !== round((float) $producto->precio, 2)) {
                    $producto->precio = $detalle->precio_venta;
                    $producto->save();
                }
            }

            $compra->estado = 'recibida';
            $compra->recibida_en = now();
            $compra->usuario_id = $usuarioId;
            $compra->save();

            return $compra;
        });
    }

    /**
     * Calcula una línea. Público para que la vista previa y las pruebas usen
     * exactamente la misma aritmética.
     *
     * @return array{unidades:int, valor:float, igv:float, importe:float, costo_unitario_base:float}
     */
    public function calcularLinea(int $cantidad, int $factor, float $costo, float $descuentoPct, bool $conIgv, bool $gravado): array
    {
        $tasa = $gravado ? $this->fiscales->igv() / 100 : 0.0;
        $unidades = $cantidad * max(1, $factor);
        $neto = $cantidad * $costo * (1 - min(100, max(0, $descuentoPct)) / 100);

        if ($conIgv) {
            $importe = round($neto, 2);
            $valor = round($importe / (1 + $tasa), 2);
        } else {
            $valor = round($neto, 2);
            $importe = round($valor * (1 + $tasa), 2);
        }

        return [
            'unidades' => $unidades,
            'valor' => $valor,
            'igv' => round($importe - $valor, 2),
            'importe' => $importe,
            'costo_unitario_base' => $unidades > 0 ? round($importe / $unidades, 4) : 0.0,
        ];
    }

    /** @param  list<array<string, mixed>>  $items */
    private function reemplazarItems(Compra $compra, array $items): void
    {
        $compra->detalles()->delete();

        $productos = Producto::whereIn('id', collect($items)->pluck('producto_id'))->get()->keyBy('id');
        $conIgv = (bool) $compra->precios_incluyen_igv;

        foreach ($items as $item) {
            $producto = $productos[(int) $item['producto_id']];
            $linea = $this->calcularLinea(
                (int) $item['cantidad'],
                (int) ($item['factor'] ?? 1),
                (float) $item['costo_unitario'],
                (float) ($item['descuento_pct'] ?? 0),
                $conIgv,
                $producto->estaGravado(),
            );

            CompraDetalle::create([
                'compra_id' => $compra->id,
                'producto_id' => $producto->id,
                'cantidad' => (int) $item['cantidad'],
                'factor' => max(1, (int) ($item['factor'] ?? 1)),
                'codigo_lote' => ($l = trim((string) ($item['codigo_lote'] ?? ''))) !== '' ? mb_strtoupper($l) : null,
                'fecha_vencimiento' => $item['fecha_vencimiento'] ?? null,
                'costo_unitario' => (float) $item['costo_unitario'],
                'descuento_pct' => (float) ($item['descuento_pct'] ?? 0),
                'precio_venta' => isset($item['precio_venta']) && $item['precio_venta'] !== '' ? (float) $item['precio_venta'] : null,
            ] + $linea);

        }
    }

    /**
     * Totales de la cabecera a partir de las líneas guardadas.
     *
     * Público para la vista previa y las pruebas.
     *
     * @return array{lineas: float, descuento_monto: float, percepcion_monto: float, flete: float, total: float, factor_costo: float}
     */
    public function totalesCabecera(float $lineas, string $descuentoTipo, float $descuentoValor, float $percepcionPct, float $flete): array
    {
        $descuento = $descuentoTipo === 'monto'
            ? min(max(0, $descuentoValor), $lineas)
            : round($lineas * min(100, max(0, $descuentoValor)) / 100, 2);
        $neto = round($lineas - $descuento, 2);
        $percepcion = round($neto * max(0, $percepcionPct) / 100, 2);
        $flete = round(max(0, $flete), 2);

        return [
            'lineas' => round($lineas, 2),
            'descuento_monto' => round($descuento, 2),
            'percepcion_monto' => $percepcion,
            'flete' => $flete,
            'total' => round($neto + $percepcion + $flete, 2),
            /* Cuánto costó de verdad cada sol de mercadería. */
            'factor_costo' => $lineas > 0 ? ($neto + $flete) / $lineas : 1.0,
        ];
    }

    private function recalcularTotales(Compra $compra): void
    {
        $detalles = $compra->detalles()->get();
        $subtotal = (float) $detalles->sum('valor');
        $lineas = (float) $detalles->sum('importe');

        $t = $this->totalesCabecera(
            $lineas,
            (string) ($compra->descuento_tipo ?: 'pct'),
            (float) $compra->descuento_valor,
            (float) $compra->percepcion_pct,
            (float) $compra->flete,
        );

        /* El descuento global baja base e IGV en la misma proporción. */
        $proporcion = $lineas > 0 ? ($lineas - $t['descuento_monto']) / $lineas : 1.0;

        foreach ($detalles as $detalle) {
            $detalle->costo_unitario_base = $detalle->unidades > 0
                ? round((float) $detalle->importe * $t['factor_costo'] / $detalle->unidades, 4)
                : 0;
            $detalle->save();
        }

        $subtotalNeto = round($subtotal * $proporcion, 2);

        $compra->forceFill([
            'subtotal' => $subtotalNeto,
            'igv' => round($lineas - $t['descuento_monto'] - $subtotalNeto, 2),
            'descuento_monto' => $t['descuento_monto'],
            'percepcion_monto' => $t['percepcion_monto'],
            'total' => $t['total'],
        ])->save();
    }

    private function siguienteNumero(): string
    {
        $ultimo = Compra::where('numero_compra', 'like', 'OC-%')
            ->orderByDesc('id')
            ->value('numero_compra');
        $n = $ultimo !== null ? ((int) substr($ultimo, 3)) + 1 : 1;

        do {
            $numero = 'OC-'.str_pad((string) $n++, 6, '0', STR_PAD_LEFT);
        } while (Compra::where('numero_compra', $numero)->exists());

        return $numero;
    }
}
