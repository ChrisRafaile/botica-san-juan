<?php

namespace App\Services;

use App\Exceptions\VentaSinStockException;
use App\Models\IncidenciaVenta;
use App\Models\NotificacionPagoMovil;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\PedidoDetalleLote;
use App\Models\PedidoPago;
use App\Models\Producto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Registro de una venta de mostrador.
 *
 * Todo ocurre dentro de una sola transacción: o se guardan la venta, el
 * descuento de stock, el desglose por lotes y las incidencias, o no se guarda
 * nada. No puede existir una venta cuyo stock no se descontó, ni un stock
 * descontado sin venta que lo justifique.
 *
 * REGLAS DE NEGOCIO IMPLEMENTADAS
 *
 *  1. Venta parcial permitida. Si se piden 10 y hay 7, se venden 7 y se
 *     registra la incidencia. Nunca se genera stock negativo ni se bloquea la
 *     venta: quien decide si acepta las 7 es el cliente, no el software.
 *
 *  2. FEFO con reparto entre lotes. Si el lote más próximo a vencer tiene 3 y
 *     se piden 5, salen 3 de ese y 2 del siguiente. La boleta muestra una sola
 *     línea de 5 unidades; el desglose queda registrado para trazabilidad.
 *
 *  3. Precio por forma de venta. Unidad, blíster y caja tienen precio propio
 *     con descuento; el importe de la línea se calcula con el precio de la
 *     forma elegida, no multiplicando el unitario.
 *
 *  4. Desglose fiscal. Los productos exonerados de IGV se separan de los
 *     gravados, porque de eso dependen tanto la boleta como el reporte al
 *     contador.
 */
class VentaService
{
    public function __construct(
        private readonly InventarioService $inventario,
        private readonly InventarioFefoService $inventarioFefo,
    ) {
    }

    /**
     * Comprueba la disponibilidad de un carrito antes de cobrar.
     *
     * El punto de venta llama a esto mientras se arma la venta, para poder
     * avisar "pediste 10, solo hay 7" antes de que el cliente pague. No
     * modifica nada.
     *
     * @param  array<int, array{producto_id:int, unidad_venta:string, cantidad:int, precio_unitario?:float|null}>  $items
     */
    public function verificarDisponibilidad(array $items): array
    {
        $resultado = [];

        foreach ($items as $item) {
            $producto = Producto::find($item['producto_id']);

            if ($producto === null) {
                $resultado[] = [
                    'producto_id' => $item['producto_id'],
                    'error'       => 'Producto no encontrado',
                ];
                continue;
            }

            $factor            = $this->inventario->factorUnidades($producto, $item['unidad_venta']);
            $unidadesPedidas   = $factor * max(0, (int) $item['cantidad']);
            $simulacion        = $this->inventario->simularFefo($producto->id, $unidadesPedidas);

            $resultado[] = [
                'producto_id'         => $producto->id,
                'nombre'              => $producto->nombre,
                'unidad_venta'        => $item['unidad_venta'],
                'cantidad_solicitada' => (int) $item['cantidad'],
                'unidades_pedidas'    => $unidadesPedidas,
                'unidades_disponibles'=> $simulacion['atendido'],
                'faltante'            => $simulacion['faltante'],
                'suficiente'          => $simulacion['faltante'] === 0,
                /* Cuántas unidades de venta completas se pueden entregar.
                   Si pidió 2 cajas y solo alcanza para 1, aquí sale 1. */
                'cantidad_atendible'  => $factor > 0 ? intdiv($simulacion['atendido'], $factor) : 0,
                'lotes'               => $simulacion['asignaciones'],
            ];
        }

        return $resultado;
    }

    /**
     * Registra la venta.
     *
     * Los pagos se validan y guardan DESPUÉS de calcular el total, nunca antes:
     * el importe que se cobra es el que resulta del stock realmente entregado,
     * no el que traía la petición. Si el cliente pagó por una cantidad que al
     * final no se pudo entregar, el cobro tiene que cuadrar con lo entregado.
     *
     * @param  array<int, array{producto_id:int, unidad_venta:string, cantidad:int}>  $items
     * @param  array{cliente_nombre?:string, cliente_documento?:string, cliente_tipo_documento?:string, cliente_telefono?:string, observacion?:string}  $datosCliente
     * @param  array<int, array{medio:string, monto?:float, monto_recibido?:float, referencia?:string}>  $pagos
     */
    public function registrar(
        array $items,
        array $datosCliente = [],
        ?int $vendedorId = null,
        ?int $usuarioClienteId = null,
        array $pagos = [],
        string $origen = Pedido::ORIGEN_POS,
    ): Pedido {
        if ($items === []) {
            throw new RuntimeException('No se puede registrar una venta sin productos.');
        }

        return DB::transaction(function () use ($items, $datosCliente, $vendedorId, $usuarioClienteId, $pagos, $origen) {
            /* Bloqueo canónico global: productos (id asc) y lotes (id asc) antes de
               cualquier descuento para evitar interbloqueos concurrentes. */
            $productoIds = array_values(array_unique(array_map(fn ($it) => (int) $it['producto_id'], $items)));
            sort($productoIds, SORT_NUMERIC);
            $this->inventarioFefo->bloquearParaVenta($productoIds);

            $fiscal  = app(DesgloseFiscalService::class);
            $tasaIgv = $fiscal->tasa();

            $esMostrador = $origen === Pedido::ORIGEN_POS;

            $pedido = Pedido::create([
                'usuario_id'             => $usuarioClienteId,
                'origen'                 => $origen,
                'vendedor_id'            => $vendedorId,
                'cliente_nombre'         => $datosCliente['cliente_nombre'] ?? null,
                'cliente_documento'      => $datosCliente['cliente_documento'] ?? null,
                /* Sólo lo trae el encargo del portal: en mostrador el cliente
                   está delante y no hay a quién llamar. */
                'cliente_telefono'       => $datosCliente['cliente_telefono'] ?? null,
                'cliente_tipo_documento' => $datosCliente['cliente_tipo_documento'] ?? 'sin_documento',
                'fecha'                  => now(),
                'fecha_pedido'           => now(),
                /* El canal decide el ciclo de vida, no la funcion.
                   La venta de mostrador nace cerrada: el cliente ya se llevo
                   el producto y ya pago. El encargo del portal nace abierto:
                   alguien pidio algo que todavia hay que preparar, y darlo
                   por cobrado lo metaria en la caja del dia sin que hubiera
                   entrado un sol. */
                'estado'                 => $esMostrador
                    ? Pedido::ESTADO_COMPLETADO
                    : Pedido::ESTADO_PENDIENTE,
                'estado_pago'            => $esMostrador ? 'pagado' : 'pendiente',
                'moneda'                 => 'PEN',
                'observacion'            => $datosCliente['observacion'] ?? null,
                'total'                  => 0,
                'subtotal_gravado'       => 0,
                'subtotal_exonerado'     => 0,
                'igv'                    => 0,
                'tasa_igv'               => $tasaIgv,
            ]);

            $baseGravada   = 0.0;
            $baseExonerada = 0.0;
            $baseInafecta  = 0.0;
            $lineasCreadas = 0;

            foreach ($items as $item) {
                $producto = Producto::whereKey($item['producto_id'])->first();

                if ($producto === null) {
                    throw new RuntimeException("Producto {$item['producto_id']} no existe.");
                }

                /* El punto de venta siempre declara la presentacion; el
                   portal web vende por unidad y no la envia. Sin este
                   respaldo la clave ausente tumbaba el checkout entero. */
                $unidadVenta = $item['unidad_venta'] ?? 'unidad';
                $cantidadPedida = max(0, (int) $item['cantidad']);

                if ($cantidadPedida === 0) {
                    continue;
                }

                $factor          = $this->inventario->factorUnidades($producto, $unidadVenta);
                $unidadesPedidas = $factor * $cantidadPedida;

                /* La entrega parcial es una regla de MOSTRADOR, no del portal.
                   ------------------------------------------------------------
                   En el mostrador tiene sentido: el boticario le dice al
                   cliente que solo quedan siete de los diez que pidio, el
                   cliente acepta y se lleva siete. Hay una conversacion.

                   Por la web no hay nadie con quien hablar: aplicar la misma
                   regla significaria cobrarle a alguien siete unidades cuando
                   encargo diez, sin preguntarle. El encargo se rechaza entero
                   y el cliente decide. */
                if (! $esMostrador) {
                    $disponible = $this->inventario->disponible((int) $producto->id);

                    if ($disponible < $unidadesPedidas) {
                        throw new VentaSinStockException(sprintf(
                            'No hay stock suficiente de %s: se pidieron %d unidades y hay %d.',
                            $producto->nombre,
                            $unidadesPedidas,
                            $disponible,
                        ));
                    }
                }

                /* Descuenta lo que haya, siguiendo FEFO. Devuelve cuánto pudo
                   entregar y cuánto faltó. */
                $reparto = $this->inventario->descontar(
                    producto: $producto,
                    unidades: $unidadesPedidas,
                    referenciaTipo: 'pedido',
                    referenciaId: $pedido->id,
                    usuarioId: $vendedorId,
                    tipoMovimiento: 'venta',
                );

                $unidadesEntregadas = $reparto['atendido'];

                /* Si no se pudo entregar ni una unidad, no se crea la línea:
                   una línea de cero confunde en la boleta. La incidencia sí se
                   registra, porque la demanda existió. */
                if ($unidadesEntregadas === 0) {
                    $this->registrarIncidencia(
                        $pedido->id, null, $producto->id, 'stock_insuficiente',
                        $unidadesPedidas, 0, $vendedorId,
                        'Sin stock disponible al momento de la venta.'
                    );
                    continue;
                }

                /* La cantidad facturada se expresa en la forma de venta
                   elegida. Al entregar parcialmente puede quedar una fracción
                   (por ejemplo, 7 unidades de una caja de 10): en ese caso la
                   línea se factura en unidades sueltas, que es lo que
                   realmente se entrega y cobra. */
                $unidadVentaFinal = $unidadVenta;
                $factorFinal      = $factor;
                $cantidadFinal    = intdiv($unidadesEntregadas, $factor);

                if ($unidadesEntregadas % $factor !== 0) {
                    $unidadVentaFinal = 'unidad';
                    $factorFinal      = 1;
                    $cantidadFinal    = $unidadesEntregadas;
                }

                $precioUnidadVenta = $this->inventario->precioUnidadVenta($producto, $unidadVentaFinal);

                /* Precio editado en la caja (P.U.). Vale para la forma pedida;
                   si la entrega parcial obligó a facturar en unidades sueltas,
                   se reparte por unidad para no cobrar de más ni de menos. */
                if (isset($item['precio_unitario']) && (float) $item['precio_unitario'] > 0) {
                    $editado = (float) $item['precio_unitario'];
                    $precioUnidadVenta = $unidadVentaFinal === $unidadVenta
                        ? round($editado, 2)
                        : round($editado / max(1, $factor), 2);
                }
                $subtotal          = round($precioUnidadVenta * $cantidadFinal, 2);

                /* La afectación es del PRODUCTO, no de la presentación: la
                   misma amoxicilina tributa igual suelta, en blíster o en caja.
                   Se copia a la línea para dejarla congelada: si mañana cambia
                   la lista de exonerados, esta boleta debe seguir diciendo lo
                   que dijo el día que se emitió. */
                $afectacion = $producto->tipo_afectacion_igv ?? Producto::GRAVADO;

                $detalle = PedidoDetalle::create([
                    'pedido_id'           => $pedido->id,
                    'producto_id'         => $producto->id,
                    'unidad_venta'        => $unidadVentaFinal,
                    'factor_unidades'     => $factorFinal,
                    'cantidad'            => $cantidadFinal,
                    'cantidad_unidades'   => $unidadesEntregadas,
                    'precio_unitario'     => $precioUnidadVenta,
                    'precio'              => $precioUnidadVenta,
                    'subtotal'            => $subtotal,
                    'tipo_afectacion_igv' => $afectacion,
                ]);

                $lineasCreadas++;

                /* Desglose por lote: lo que hace posible la trazabilidad. */
                foreach ($reparto['asignaciones'] as $asignacion) {
                    PedidoDetalleLote::create([
                        'pedido_detalle_id' => $detalle->id,
                        'lote_id'           => $asignacion['lote_id'],
                        'cantidad_unidades' => $asignacion['cantidad'],
                        'codigo_lote'       => $asignacion['codigo_lote'],
                        'fecha_vencimiento' => $asignacion['fecha_vencimiento'],
                    ]);
                }

                if ($reparto['faltante'] > 0) {
                    $this->registrarIncidencia(
                        $pedido->id, $detalle->id, $producto->id, 'stock_insuficiente',
                        $unidadesPedidas, $unidadesEntregadas, $vendedorId,
                        sprintf(
                            'Se solicitaron %d unidades y se entregaron %d. Faltaron %d.',
                            $unidadesPedidas, $unidadesEntregadas, $reparto['faltante']
                        )
                    );
                }

                /* Reparto fiscal. Exonerado e inafecto se separan porque el
                   comprobante electrónico los declara en casillas distintas:
                   el exonerado está dentro del ámbito del impuesto pero
                   dispensado por ley; el inafecto queda fuera del ámbito. */
                match ($afectacion) {
                    Producto::EXONERADO => $baseExonerada += $subtotal,
                    Producto::INAFECTO  => $baseInafecta += $subtotal,
                    default             => $baseGravada += $subtotal,
                };
            }

            /* Si no se pudo entregar NADA, no hay venta que registrar. Sin esta
               guarda quedaba un pedido fantasma: total 0, sin líneas y con una
               sola incidencia. La excepción revierte la transacción completa,
               así que tampoco quedan movimientos ni el pedido vacío. */
            if ($lineasCreadas === 0) {
                throw new VentaSinStockException(
                    'No hay stock disponible para ninguno de los productos solicitados.'
                );
            }

            /* El desglose lo hace DesgloseFiscalService, el mismo que usa el
               carrito del portal. Si viviera aquí, el total que el cliente ve
               en la web y el de su boleta podrían separarse sin que nadie lo
               notase hasta que él los comparase. */
            $desglose = $fiscal->repartir($baseGravada, $baseExonerada, $baseInafecta);
            $igv      = $desglose['igv'];
            $total    = $desglose['total'];

            /* Un encargo del portal todavia no se ha cobrado: registrar
               ahi un pago en efectivo por el total lo daria por cobrado y
               cuadraria la caja del dia contra dinero que no entro. El cobro
               llega despues, por la pasarela o al recoger en mostrador. */
            $medioResumen = $esMostrador
                ? $this->registrarPagos($pedido, $pagos, $total)
                : null;

            $pedido->update([
                'subtotal_gravado'   => $desglose['subtotal_gravado'],
                'subtotal_exonerado' => $desglose['subtotal_exonerado'],
                'subtotal_inafecto'  => $desglose['subtotal_inafecto'],
                'igv'                => $igv,
                'total'              => $total,
                'medio_pago'         => $medioResumen,
            ]);

            return $pedido->fresh(['detalles.lotesAsignados', 'incidencias', 'pagos']);
        });
    }

    /**
     * Valida y guarda el cobro. Devuelve el resumen para `pedidos.medio_pago`.
     *
     * Reglas, y el porqué de cada una:
     *
     * - Sin datos de pago se asume efectivo exacto. Es lo que ocurre en el
     *   mostrador la mayoría de las veces y lo que hacía el sistema anterior;
     *   obligar a declararlo volvería más lenta la venta típica.
     *
     * - Los montos deben sumar EXACTAMENTE el total. Ni de más ni de menos: un
     *   cobro que no cuadra con la venta es un descuadre de caja esperando a
     *   aparecer al cierre del día, y para entonces ya nadie recuerda cuál fue.
     *
     * - El vuelto sale sólo del efectivo. De una tarjeta o un Yape no se da
     *   vuelto: si el cliente transfirió de más, eso se devuelve por el mismo
     *   medio, no sacando billetes de la gaveta.
     *
     * - Un solo pago en efectivo por venta. Dos entregas de billetes son una
     *   sola entrega; separarlas sólo complica el arqueo.
     */
    private function registrarPagos(Pedido $pedido, array $pagos, float $total): string
    {
        /* Venta de S/ 0.00: no hay nada que cobrar ni medio que declarar. */
        if ($total <= 0) {
            return 'efectivo';
        }

        if ($pagos === []) {
            $pagos = [['medio' => 'efectivo', 'monto' => $total, 'monto_recibido' => $total]];
        }

        $suma = 0.0;
        $mediosVistos = [];
        $lineas = [];
        /** @var array<int, NotificacionPagoMovil> $avisos */
        $avisos = [];

        foreach ($pagos as $pago) {
            $medio = strtolower(trim((string) ($pago['medio'] ?? '')));

            if (! in_array($medio, PedidoPago::MEDIOS, true)) {
                throw new RuntimeException("Medio de pago no válido: {$medio}");
            }

            if ($medio === 'efectivo' && in_array('efectivo', $mediosVistos, true)) {
                throw new RuntimeException('Sólo se admite un pago en efectivo por venta.');
            }

            $mediosVistos[] = $medio;

            /* Con un solo medio el monto se deduce del total: el vendedor no
               debería teclear una cifra que el sistema ya conoce. Con pago
               dividido sí hay que declararlo — ahí el reparto es una decisión
               del cliente que el sistema no puede adivinar. */
            if (isset($pago['monto'])) {
                $monto = round((float) $pago['monto'], 2);
            } elseif (count($pagos) === 1) {
                $monto = round($total, 2);
            } else {
                throw new RuntimeException(
                    "Con pago dividido, cada medio debe indicar su importe (falta el de {$medio})."
                );
            }

            if ($monto <= 0) {
                throw new RuntimeException('Cada medio de pago debe cubrir un importe mayor que cero.');
            }

            $recibido = null;
            $vuelto   = null;

            if ($medio === 'efectivo') {
                $recibido = isset($pago['monto_recibido'])
                    ? round((float) $pago['monto_recibido'], 2)
                    : $monto;

                if ($recibido + 0.005 < $monto) {
                    throw new RuntimeException(
                        sprintf('El efectivo recibido (S/ %.2f) no cubre S/ %.2f.', $recibido, $monto)
                    );
                }

                $vuelto = round($recibido - $monto, 2);
            }

            $suma += $monto;

            $linea = [
                'pedido_id'      => $pedido->id,
                'medio'          => $medio,
                'monto'          => $monto,
                'monto_recibido' => $recibido,
                'vuelto'         => $vuelto,
                'referencia'     => isset($pago['referencia'])
                    ? (trim((string) $pago['referencia']) ?: null)
                    : null,
            ];

            $aviso = $this->avisoVinculable($pago, $medio, $monto, $avisos);
            if ($aviso !== null) {
                $avisos[$aviso->id] = $aviso;
                $linea['remitente']                  = $aviso->remitente;
                $linea['codigo_seguridad']           = $aviso->codigo_seguridad;
                $linea['notificacion_pago_movil_id'] = $aviso->id;
            }

            $lineas[] = $linea;
        }

        /* Tolerancia de medio céntimo: es error de redondeo al sumar decimales,
           no una diferencia real de caja. */
        if (abs(round($suma, 2) - round($total, 2)) > 0.005) {
            throw new RuntimeException(
                sprintf('Los pagos suman S/ %.2f y la venta es de S/ %.2f.', $suma, $total)
            );
        }

        foreach ($lineas as $linea) {
            PedidoPago::create($linea);
        }

        foreach ($avisos as $aviso) {
            $aviso->update([
                'estado'    => NotificacionPagoMovil::VINCULADO,
                'pedido_id' => $pedido->id,
            ]);
        }

        $unicos = array_values(array_unique($mediosVistos));

        return count($unicos) === 1 ? $unicos[0] : 'mixto';
    }

    /**
     * El aviso de Yape o Plin que el vendedor eligió para esta línea, si se
     * puede vincular.
     *
     * NUNCA BLOQUEA EL COBRO. Si el aviso ya se usó en otra venta, se
     * descartó, no existe o su monto no coincide con el de la línea, la venta
     * se registra igual, solo que sin vínculo. El celular puede quedarse sin
     * batería o sin datos y el cobro no puede depender de él.
     *
     * Se bloquea la fila (`lockForUpdate`) para que dos cajas que eligen el
     * mismo aviso a la vez no lo vinculen a dos ventas: la segunda espera,
     * lo encuentra ya vinculado y sigue sin él.
     *
     * @param  array<int, NotificacionPagoMovil>  $yaElegidos
     */
    private function avisoVinculable(array $pago, string $medio, float $monto, array $yaElegidos): ?NotificacionPagoMovil
    {
        $id = $pago['notificacion_id'] ?? null;

        if ($id === null || ! in_array($medio, ['yape', 'plin'], true)) {
            return null;
        }

        $id = (int) $id;
        if ($id <= 0 || isset($yaElegidos[$id])) {
            return null;
        }

        $aviso = NotificacionPagoMovil::whereKey($id)->lockForUpdate()->first();

        if ($aviso === null
            || $aviso->estado !== NotificacionPagoMovil::PENDIENTE
            || abs((float) $aviso->monto - $monto) > 0.005) {
            Log::notice('Pago móvil no vinculado a la venta', [
                'notificacion_id' => $id,
                'estado'          => $aviso?->estado,
            ]);

            return null;
        }

        return $aviso;
    }

    private function registrarIncidencia(
        ?int $pedidoId,
        ?int $detalleId,
        int $productoId,
        string $tipo,
        int $solicitada,
        int $atendida,
        ?int $usuarioId,
        string $observacion,
    ): void {
        IncidenciaVenta::create([
            'pedido_id'           => $pedidoId,
            'pedido_detalle_id'   => $detalleId,
            'producto_id'         => $productoId,
            'tipo'                => $tipo,
            'cantidad_solicitada' => $solicitada,
            'cantidad_atendida'   => $atendida,
            'usuario_id'          => $usuarioId,
            'observacion'         => $observacion,
        ]);
    }
}
