<?php

namespace App\Http\Controllers;

use App\Exceptions\ComprobanteNoEmitibleException;
use App\Exceptions\VentaSinStockException;
use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Pedido;
use App\Models\PedidoPago;
use App\Models\Producto;
use App\Services\CajaService;
use App\Services\ComprobanteService;
use App\Services\InventarioService;
use App\Services\NotaVentaService;
use App\Services\Sunat\EnvioComprobante;
use App\Services\VentaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Punto de venta de mostrador.
 *
 * La prioridad aquí es la velocidad de atención: quien está detrás del
 * mostrador tiene un cliente esperando. Por eso la búsqueda devuelve poco y
 * rápido, y la verificación de stock se resuelve en una sola llamada para
 * todo el carrito en lugar de una por producto.
 */
class PosController extends Controller
{
    public function __construct(
        private readonly InventarioService $inventario,
        private readonly VentaService $ventas,
        private readonly CajaService $caja,
        private readonly ComprobanteService $comprobantes,
        private readonly EnvioComprobante $envio,
        private readonly NotaVentaService $notas,
    ) {
    }

    /**
     * Búsqueda de productos para el mostrador.
     *
     * GET /api/pos/productos?q=paracetamol
     *
     * Devuelve solo lo que la pantalla de venta necesita pintar, no el
     * producto completo: en una búsqueda mientras el cliente espera, cada
     * campo de más es latencia.
     *
     * Busca por nombre, principio activo y código de barras. Lo del código de
     * barras es deliberado aunque hoy no usen escáner: el día que conecten
     * uno, el lector escribe el código en el mismo cuadro de búsqueda y
     * funciona sin cambiar nada.
     */
    public function buscarProductos(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'q'     => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            /* Modo catálogo para la cuadrícula del mostrador: lista productos
               sin exigir término de búsqueda, opcionalmente de una categoría. */
            'explorar'     => ['nullable', 'boolean'],
            'categoria_id' => ['nullable', 'integer', 'exists:categorias,id'],
            /* Lectura de un lector de código de barras o de la cámara: solo
               vale la coincidencia exacta. Mezclarla con la búsqueda por
               nombre haría que «7750...» agregara al carrito el primer
               producto cuyo nombre contenga esos dígitos. */
            'codigo'       => ['nullable', 'string', 'max:64'],
        ]);

        $codigo   = trim($datos['codigo'] ?? '');
        $termino  = trim($datos['q'] ?? '');
        $limite   = (int) ($datos['limit'] ?? 20);
        $explorar = (bool) ($datos['explorar'] ?? false);

        if ($codigo === '' && ! $explorar && mb_strlen($termino) < 2) {
            return response()->json(['data' => []]);
        }

        $productos = Producto::query()
            ->select([
                'id', 'nombre', 'concentracion', 'presentacion', 'laboratorio',
                'precio', 'precio_blister', 'precio_caja',
                'unidades_por_blister', 'blisters_por_caja', 'venta_fraccionada',
                'codigo_barras', 'principio_activo', 'requiere_receta',
                'afecto_igv', 'tipo_afectacion_igv', 'base_legal_exoneracion', 'stock',
                'imagen', 'categoria_id', 'indicaciones',
            ])
            ->when($codigo !== '', fn ($consulta) => $consulta->where('codigo_barras', '=', $codigo))
            ->when($codigo === '' && mb_strlen($termino) >= 2, function ($consulta) use ($termino) {
                $consulta->where(function ($q) use ($termino) {
                    $q->buscar($termino, ['nombre', 'principio_activo'])
                      ->orWhere('codigo_barras', '=', $termino);
                    /* Código interno: el id del producto (p. ej. 4020). */
                    if (ctype_digit($termino) && strlen($termino) <= 9) {
                        $q->orWhere('id', (int) $termino);
                    }
                });
            })
            ->when(! empty($datos['categoria_id']), fn ($consulta) => $consulta->where('categoria_id', $datos['categoria_id']))
            ->orderBy('nombre')
            ->limit($limite)
            ->get();

        /* El stock que importa en mostrador es el vendible, no el contable:
           un producto puede tener 40 unidades y ninguna apta si está todo
           vencido. Se resuelve en una sola consulta agrupada para no lanzar
           una por producto. */
        $idsProductos = $productos->pluck('id');

        $disponibles = Lote::query()
            ->selectRaw('producto_id, SUM(cantidad_actual) AS total')
            ->whereIn('producto_id', $idsProductos)
            ->disponible()
            ->groupBy('producto_id')
            ->pluck('total', 'producto_id');

        /* Primer lote FEFO que se consumiría al vender, resuelto en una sola
           consulta (DISTINCT ON de PostgreSQL) para pintar el semáforo Nd
           en cada tarjeta del mostrador sin caer en N+1. */
        $lotesFefo = $idsProductos->isEmpty()
            ? collect()
            : Lote::query()
                ->selectRaw('DISTINCT ON (producto_id) id, producto_id, codigo_lote, fecha_vencimiento')
                ->whereIn('producto_id', $idsProductos)
                ->disponible()
                ->orderBy('producto_id')
                ->orderByRaw('fecha_vencimiento ASC NULLS LAST')
                ->orderBy('id')
                ->get()
                ->keyBy('producto_id');

        $respuesta = $productos->map(function (Producto $p) use ($disponibles, $lotesFefo) {
            $disponible = (int) ($disponibles[$p->id] ?? 0);
            $loteFefo = $lotesFefo->get($p->id);

            return [
                'id'                  => $p->id,
                'nombre'              => $p->nombre,
                'concentracion'       => $p->concentracion,
                'presentacion'        => $p->presentacion,
                'laboratorio'         => $p->laboratorio,
                'principio_activo'    => $p->principio_activo,
                'indicaciones'        => $p->indicaciones,
                'codigo_barras'       => $p->codigo_barras,
                'imagen'              => $p->imagen,
                'imagen_url'          => $p->imagen_url,
                'categoria_id'        => $p->categoria_id,
                'requiere_receta'     => (bool) $p->requiere_receta,
                'afecto_igv'          => (bool) $p->afecto_igv,
                /* El tratamiento es del producto y vale igual para las tres
                   presentaciones: la pantalla no debe derivarlo de la forma
                   de venta elegida. */
                'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
                'afectacion'          => $p->etiquetaAfectacion(),
                'stock_contable'      => (int) $p->stock,
                'stock_disponible'    => $disponible,
                'dias_para_vencer'    => $loteFefo?->diasParaVencer(),
                'nivel_vencimiento'   => $loteFefo?->nivelVencimiento(),
                /* El lote que saldrá primero (FEFO), para decírselo al
                   cliente en el mostrador: "vence en agosto del 2028". */
                'lote_fefo'           => $loteFefo ? [
                    'codigo_lote'       => $loteFefo->codigo_lote,
                    'fecha_vencimiento' => $loteFefo->fecha_vencimiento?->toDateString(),
                ] : null,
                'venta_fraccionada'   => (bool) $p->venta_fraccionada,
                /* Formas de venta con su precio y su equivalencia. El POS las
                   pinta tal cual: no tiene que calcular nada. */
                'formas_venta'        => $this->formasVenta($p, $disponible),
            ];
        });

        return response()->json(['data' => $respuesta]);
    }

    /**
     * Formas en que se puede vender un producto, con precio y disponibilidad.
     *
     * Una forma se marca como no disponible cuando no alcanza ni para una
     * unidad de ella: si quedan 7 sueltas, la caja de 50 no se ofrece.
     */
    private function formasVenta(Producto $producto, int $disponible): array
    {
        $formas = [];

        foreach (['unidad', 'blister', 'caja'] as $forma) {
            if ($forma === 'blister' && (int) $producto->unidades_por_blister <= 1) {
                continue; // un blíster de 1 sería la misma unidad
            }
            if ($forma === 'caja' && empty($producto->blisters_por_caja)) {
                continue;
            }

            $factor = $this->inventario->factorUnidades($producto, $forma);
            if ($forma === 'caja' && $factor <= 1) {
                continue; // una caja de 1 tampoco es otra presentación
            }

            $formas[] = [
                'unidad_venta'     => $forma,
                'factor_unidades'  => $factor,
                'precio'           => round($this->inventario->precioUnidadVenta($producto, $forma), 2),
                'maximo_vendible'  => intdiv($disponible, $factor),
                'disponible'       => $disponible >= $factor,
            ];
        }

        return $formas;
    }

    /**
     * Catálogo completo para la caja sin conexión.
     *
     * GET /api/pos/catalogo?desde=2026-10-24T10:00:00-05:00
     *
     * QUE DEVUELVE Y QUE NO
     *
     * Devuelve lo que hace falta para BUSCAR y PONER PRECIO sin red. No
     * devuelve stock, y es deliberado: el stock cambia con cada venta de
     * cualquier caja, y un numero guardado esta mañana es peor que ninguno
     * porque invita a prometer lo que ya no hay. Sin conexion la pantalla
     * dice "sin verificar" en lugar de inventar una cifra.
     *
     * `desde` hace la descarga incremental. La primera vez bajan las 884
     * filas; a partir de ahi solo lo que cambio, que en una botica son unas
     * pocas al dia. Bajar el catalogo entero en cada inicio de sesion gasta
     * trafico de Neon sin ninguna ganancia.
     */
    public function catalogo(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
        ]);

        $consulta = Producto::query()
            ->select([
                'id', 'nombre', 'concentracion', 'presentacion', 'laboratorio',
                'principio_activo', 'codigo_barras', 'requiere_receta',
                'afecto_igv', 'tipo_afectacion_igv',
                'precio', 'precio_blister', 'precio_caja',
                'unidades_por_blister', 'blisters_por_caja', 'venta_fraccionada',
                'imagen', 'indicaciones', 'updated_at',
            ])
            ->where('precio', '>', 0)
            ->orderBy('id');

        if (! empty($datos['desde'])) {
            $consulta->where('updated_at', '>', $datos['desde']);
        }

        $productos = $consulta->get()->map(fn (Producto $p) => [
            'id'                   => $p->id,
            'nombre'               => $p->nombre,
            'concentracion'        => $p->concentracion,
            'presentacion'         => $p->presentacion,
            'laboratorio'          => $p->laboratorio,
            'principio_activo'     => $p->principio_activo,
            'indicaciones'         => $p->indicaciones,
            'codigo_barras'        => $p->codigo_barras,
            'requiere_receta'      => (bool) $p->requiere_receta,
            'afecto_igv'           => (bool) $p->afecto_igv,
            'tipo_afectacion_igv'  => $p->tipo_afectacion_igv,
            'afectacion'           => $p->etiquetaAfectacion(),
            'precio'               => (float) $p->precio,
            'precio_blister'       => $p->precio_blister !== null ? (float) $p->precio_blister : null,
            'precio_caja'          => $p->precio_caja !== null ? (float) $p->precio_caja : null,
            'unidades_por_blister' => $p->unidades_por_blister !== null ? (int) $p->unidades_por_blister : null,
            'blisters_por_caja'    => $p->blisters_por_caja !== null ? (int) $p->blisters_por_caja : null,
            'venta_fraccionada'    => (bool) $p->venta_fraccionada,
            /* La foto viaja para que el buscador sin red muestre la misma
               miniatura que con red. Solo la URL: el archivo se pide a R2
               cuando hay conexión y, si no la hay, queda el respaldo. Va
               tal cual la guarda la base, como en /pos/productos. */
            'imagen'               => $p->imagen,
            'actualizado_en'       => $p->updated_at?->toIso8601String(),
        ]);

        return response()->json([
            'data'        => $productos,
            'total'       => $productos->count(),
            /* Marca de corte para el siguiente incremental. Se toma del
               servidor y no del reloj de la caja: si el equipo va atrasado,
               una marca local se perderia cambios. */
            'sincronizado_en' => now()->toIso8601String(),
        ]);
    }

    /**
     * Comprueba el carrito completo antes de cobrar.
     *
     * POST /api/pos/verificar
     *
     * Es lo que permite avisar "pediste 10, solo hay 7" ANTES de que el
     * cliente pague, que es la regla acordada con el negocio. No modifica
     * nada: se puede llamar tantas veces como haga falta.
     */
    public function verificar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'items'                 => ['required', 'array', 'min:1'],
            'items.*.producto_id'   => ['required', 'integer', 'exists:productos,id'],
            'items.*.unidad_venta'  => ['required', Rule::in(['unidad', 'blister', 'caja'])],
            'items.*.cantidad'      => ['required', 'integer', 'min:1'],
        ]);

        $verificacion = $this->ventas->verificarDisponibilidad($datos['items']);

        return response()->json([
            'data' => $verificacion,
            'hay_faltantes' => collect($verificacion)->contains(fn ($v) => ($v['faltante'] ?? 0) > 0),
        ]);
    }

    /**
     * Registra la venta.
     *
     * POST /api/pos/ventas
     *
     * `confirmar_parcial` es la salvaguarda de la regla de negocio: si falta
     * stock y el vendedor no ha confirmado explícitamente, la petición se
     * rechaza con el detalle de lo que falta. Así nunca se cobra una entrega
     * parcial sin que alguien lo haya aceptado a conciencia.
     */
    public function registrarVenta(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'items'                    => ['required', 'array', 'min:1'],
            'items.*.producto_id'      => ['required', 'integer', 'exists:productos,id'],
            'items.*.unidad_venta'     => ['required', Rule::in(['unidad', 'blister', 'caja'])],
            'items.*.cantidad'         => ['required', 'integer', 'min:1'],
            /* Precio unitario editado en la caja (P.U.), por la forma de
               venta de la línea y con IGV. Sin él vale el de la ficha. */
            'items.*.precio_unitario'  => ['nullable', 'numeric', 'min:0.01', 'max:100000'],

            /* Idempotencia del cobro en linea.
               -----------------------------------------------------------------
               La caja genera su UUID antes de pedir el cobro, con red o sin
               ella. Sirve para el caso que mas duele: la peticion sale, el
               servidor registra la venta y la respuesta se pierde por el
               camino. Sin esta clave, la caja no sabe si la venta entro; si
               reintenta, duplica, y si no reintenta, pierde una venta real.
               Con ella puede reintentar o pasar la venta a la cola offline sin
               arriesgar nada. */
            'uuid_local'               => ['nullable', 'uuid'],
            'nota_contingencia'        => ['nullable', 'string', 'max:20'],

            'cliente_nombre'           => ['nullable', 'string', 'max:255'],
            'cliente_documento'        => ['nullable', 'string', 'max:20'],
            'cliente_tipo_documento'   => ['nullable', Rule::in(['dni', 'ruc', 'ce', 'sin_documento'])],
            'observacion'              => ['nullable', 'string', 'max:500'],
            'confirmar_parcial'        => ['nullable', 'boolean'],

            /* Lo elige el vendedor en el modal de cobro. Sin él decide el
               documento del cliente (RUC → factura, resto → boleta). La nota
               de venta es interna: se numera e imprime, pero no va a SUNAT. */
            'tipo_comprobante'         => ['nullable', Rule::in(['boleta', 'factura', NotaVentaService::TIPO])],

            /* El cobro es opcional: sin datos se asume efectivo exacto, que es
               la venta típica de mostrador. */
            'pagos'                    => ['nullable', 'array', 'max:4'],
            'pagos.*.medio'            => ['required', Rule::in(PedidoPago::MEDIOS)],
            'pagos.*.monto'            => ['nullable', 'numeric', 'min:0.01'],
            'pagos.*.monto_recibido'   => ['nullable', 'numeric', 'min:0'],
            'pagos.*.referencia'       => ['nullable', 'string', 'max:60'],
            'pagos.*.notificacion_id'  => ['nullable', 'integer', 'min:1', 'max:999999999999999999'],
        ]);

        /* Si la caja ya cobró esta misma venta, se devuelve la que existe en
           lugar de registrar otra. Se comprueba antes que el stock: una venta
           ya registrada no vuelve a verificarse ni vuelve a descontar. */
        if (! empty($datos['uuid_local'])) {
            $yaRegistrada = Pedido::where('uuid_local', $datos['uuid_local'])->first();

            if ($yaRegistrada !== null) {
                return response()->json([
                    'message'   => 'La venta ya estaba registrada.',
                    'duplicada' => true,
                    'data'      => $this->formatearVenta($yaRegistrada),
                    'comprobante' => $this->formatearComprobante($yaRegistrada->comprobanteElectronico),
                    'nota_venta'  => $this->notas->resumen($yaRegistrada),
                ], 200);
            }
        }

        $verificacion = $this->ventas->verificarDisponibilidad($datos['items']);
        $faltantes    = collect($verificacion)->filter(fn ($v) => ($v['faltante'] ?? 0) > 0);

        if ($faltantes->isNotEmpty() && ! ($datos['confirmar_parcial'] ?? false)) {
            return response()->json([
                'message'    => 'Hay productos sin stock suficiente. Confirma la entrega parcial para continuar.',
                'requiere_confirmacion' => true,
                'faltantes'  => $faltantes->values(),
            ], 409);
        }

        try {
            /* Venta y comprobante en UNA transacción. Si el comprobante pedido
               no puede emitirse (factura sin RUC, boleta de más de S/ 700 sin
               documento), la venta se revierte entera: no queda una venta
               cobrada sin su comprobante, ni un correlativo gastado. Lo que
               no entra aquí es la llamada a SUNAT, que va después del commit. */
            [$venta, $comprobante] = DB::transaction(function () use ($datos, $request) {
                $venta = $this->ventas->registrar(
                    items: $datos['items'],
                    datosCliente: [
                        'cliente_nombre'         => $datos['cliente_nombre'] ?? null,
                        'cliente_documento'      => $datos['cliente_documento'] ?? null,
                        'cliente_tipo_documento' => $datos['cliente_tipo_documento'] ?? 'sin_documento',
                        'observacion'            => $datos['observacion'] ?? null,
                    ],
                    vendedorId: $request->user()?->id,
                    pagos: $datos['pagos'] ?? [],
                );

                /* La marca va despues de registrar, y no dentro del servicio,
                   para no ensuciar su firma con algo que solo le importa a la
                   caja. Si dos peticiones con el mismo UUID se cruzaran, el
                   indice unico de la columna hace fallar a la segunda; el
                   cliente reintenta y entonces encuentra la primera ya
                   registrada. */
                if (! empty($datos['uuid_local'])) {
                    $venta->forceFill([
                        'uuid_local'        => $datos['uuid_local'],
                        'nota_contingencia' => $datos['nota_contingencia'] ?? null,
                    ])->save();
                }

                /* Nota de venta: se numera dentro de la misma transacción y
                   no se emite comprobante electrónico. */
                if (($datos['tipo_comprobante'] ?? null) === NotaVentaService::TIPO) {
                    return [$this->notas->asignar($venta), null];
                }

                /* El tipo se valida contra el total REAL de la venta, que con
                   entrega parcial puede ser menor que el del carrito. */
                $tipo = $this->comprobantes->resolverTipo($venta, $datos['tipo_comprobante'] ?? null, estricto: true);

                return [$venta, $this->comprobantes->emitir($venta, $tipo)];
            });
        } catch (ComprobanteNoEmitibleException $e) {
            return response()->json([
                'message'           => $e->getMessage(),
                'error_comprobante' => true,
            ], 422);
        } catch (VentaSinStockException $e) {
            /* Confirmar la entrega parcial no puede convertirse en aceptar una
               venta vacía: si no hay ni una unidad que entregar, no hay venta. */
            return response()->json([
                'message'   => $e->getMessage(),
                'sin_stock' => true,
                'faltantes' => $faltantes->values(),
            ], 422);
        } catch (RuntimeException $e) {
            /* Cobro que no cuadra, medio no válido, efectivo insuficiente: son
               cosas que el vendedor corrige en pantalla, no fallos del sistema.
               La transacción ya revirtió, así que no quedó venta a medias. */
            return response()->json([
                'message'    => $e->getMessage(),
                'error_pago' => true,
            ], 422);
        }

        $cajaVinculada = false;
        $cajaAviso = null;
        $tieneEfectivo = $venta->pagos->contains(fn ($p) => $p->medio === 'efectivo');

        if ($tieneEfectivo && $request->user() !== null) {
            $movCaja = $this->caja->vincularVentaEfectivo($request->user()->id, $venta);
            $cajaVinculada = $movCaja !== null;
            if (! $cajaVinculada) {
                $cajaAviso = 'Venta registrada sin sesión de caja abierta; abre caja para cuadrar el efectivo del turno.';
            }
        }

        if ($comprobante !== null) {
            $comprobante = $this->enviarASunat($comprobante);
        }

        return response()->json([
            'message'       => 'Venta registrada.',
            'data'          => $this->formatearVenta($venta),
            'comprobante'   => $this->formatearComprobante($comprobante),
            'nota_venta'    => $this->notas->resumen($venta),
            'caja_vinculada' => $cajaVinculada,
            'caja_aviso'    => $cajaAviso,
        ], 201);
    }

    /**
     * Envía el comprobante a SUNAT en el acto, con la venta ya confirmada.
     *
     * Va FUERA de la transacción a propósito: la venta y su comprobante ya
     * existen pase lo que pase aquí. Si SUNAT o el firmante no responden, el
     * comprobante queda `pendiente` y se reintenta desde Facturación; nunca se
     * pierde la venta por un fallo de red. EnvioComprobante es idempotente, así
     * que un reintento no duplica el envío.
     */
    private function enviarASunat(ComprobanteElectronico $comprobante): ComprobanteElectronico
    {
        try {
            [, $doc] = $this->envio->enviar($comprobante->id);

            return $doc;
        } catch (Throwable $e) {
            Log::warning('sunat.envio.pos_fallido', [
                'comprobante_id' => $comprobante->id,
                'error'          => $e->getMessage(),
            ]);

            return $comprobante->fresh() ?? $comprobante;
        }
    }

    /** @return array<string, mixed>|null */
    private function formatearComprobante(?ComprobanteElectronico $c): ?array
    {
        if ($c === null) {
            return null;
        }

        return [
            'id'            => $c->id,
            'tipo'          => $c->tipo_comprobante,
            'serie'         => $c->serie,
            'numero'        => $c->serie.'-'.str_pad((string) $c->numero, 8, '0', STR_PAD_LEFT),
            'estado_sunat'  => $c->estado_sunat,
            'codigo_sunat'  => $c->codigo_respuesta_sunat,
            'mensaje_sunat' => $c->mensaje_sunat,
            'total'         => (float) $c->total,
        ];
    }

    /**
     * Despierta al firmante SUNAT antes del primer cobro.
     *
     * GET /api/pos/precalentar-sunat
     *
     * Siempre 200: es un aviso silencioso de la caja, no algo que el vendedor
     * tenga que atender. `despierto` dice si el firmante ya contestaba.
     */
    public function precalentarSunat(\App\Services\SunatClient $sunat): JsonResponse
    {
        return response()->json(['despierto' => $sunat->precalentar()])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Detalle de una venta, con su desglose por lotes.
     *
     * GET /api/pos/ventas/{pedido}
     */
    public function verVenta(Pedido $pedido): JsonResponse
    {
        $pedido->load(['detalles.producto:id,nombre,concentracion,presentacion', 'detalles.lotesAsignados', 'incidencias', 'vendedor:id,nombre']);

        return response()->json(['data' => $this->formatearVenta($pedido)]);
    }

    /**
     * Ticket térmico de una nota de venta (sin QR: no va a la SUNAT).
     *
     * GET /api/pos/ventas/{pedido}/nota-venta/ticket
     */
    public function ticketNotaVenta(Pedido $pedido): JsonResponse
    {
        if ($pedido->nota_venta_numero === null) {
            return response()->json(['message' => 'Esta venta no tiene nota de venta.'], 404);
        }

        return response()->json($this->notas->ticket($pedido));
    }

    private function formatearVenta(Pedido $pedido): array
    {
        $pedido->loadMissing(['detalles.lotesAsignados', 'detalles.producto:id,nombre,concentracion,presentacion', 'incidencias', 'pagos']);

        return [
            'id'                 => $pedido->id,
            'medio_pago'         => $pedido->medio_pago,
            'pagos'              => $pedido->pagos->map(fn ($p) => [
                'medio'          => $p->medio,
                'etiqueta'       => $p->etiqueta(),
                'monto'          => (float) $p->monto,
                'monto_recibido' => $p->monto_recibido !== null ? (float) $p->monto_recibido : null,
                'vuelto'         => $p->vuelto !== null ? (float) $p->vuelto : null,
                'referencia'     => $p->referencia,
                'remitente'      => $p->remitente,
                'codigo_seguridad' => $p->codigo_seguridad,
                'pago_movil_vinculado' => $p->notificacion_pago_movil_id !== null,
            ]),
            'fecha'              => $pedido->fecha?->toIso8601String(),
            'origen'             => $pedido->origen,
            'cliente_nombre'     => $pedido->cliente_nombre,
            'cliente_documento'  => $pedido->cliente_documento,
            'subtotal_gravado'   => (float) $pedido->subtotal_gravado,
            'subtotal_exonerado' => (float) $pedido->subtotal_exonerado,
            'igv'                => (float) $pedido->igv,
            'tasa_igv'           => (float) $pedido->tasa_igv,
            'total'              => (float) $pedido->total,
            'observacion'        => $pedido->observacion,
            'items' => $pedido->detalles->map(fn ($d) => [
                'producto_id'       => $d->producto_id,
                'nombre'            => $d->producto?->nombre,
                'presentacion'      => $d->producto?->presentacion,
                'unidad_venta'      => $d->unidad_venta,
                'cantidad'          => $d->cantidad,
                'cantidad_unidades' => $d->cantidad_unidades,
                'precio'            => (float) $d->precio,
                'subtotal'          => (float) $d->subtotal,
                /* El desglose por lote no se imprime en la boleta, pero viaja
                   en la respuesta para que el panel pueda mostrarlo. */
                'lotes' => $d->lotesAsignados->map(fn ($l) => [
                    'codigo_lote'       => $l->codigo_lote,
                    'fecha_vencimiento' => $l->fecha_vencimiento?->toDateString(),
                    'cantidad_unidades' => $l->cantidad_unidades,
                ]),
            ]),
            'incidencias' => $pedido->incidencias->map(fn ($i) => [
                'tipo'                => $i->tipo,
                'producto_id'         => $i->producto_id,
                'cantidad_solicitada' => $i->cantidad_solicitada,
                'cantidad_atendida'   => $i->cantidad_atendida,
                'faltante'            => $i->faltante(),
                'observacion'         => $i->observacion,
            ]),
        ];
    }

    /**
     * Lotes de un producto, para consulta desde el mostrador.
     *
     * GET /api/pos/productos/{producto}/lotes
     */
    public function lotesDeProducto(Producto $producto): JsonResponse
    {
        $lotes = Lote::query()
            ->delProducto($producto->id)
            ->where('cantidad_actual', '>', 0)
            ->ordenFefo()
            ->get()
            ->map(fn (Lote $l) => [
                'id'                => $l->id,
                'codigo_lote'       => $l->codigo_lote,
                'fecha_vencimiento' => $l->fecha_vencimiento?->toDateString(),
                'dias_para_vencer'  => $l->diasParaVencer(),
                'nivel_vencimiento' => $l->nivelVencimiento(),
                'cantidad_actual'   => $l->cantidad_actual,
                'estado'            => $l->estado,
                'vendible'          => $l->estado === 'activo' && ! $l->estaVencido(),
            ]);

        return response()->json(['data' => $lotes]);
    }

    /**
     * Corrección de stock desde el mostrador.
     *
     * POST /api/pos/lotes/{lote}/ajustar
     *
     * Existe porque el conteo físico y el del sistema se desfasan siempre. Si
     * el vendedor ve diez cajas y el sistema le obliga a vender siete, acaba
     * ignorando el sistema — y ahí es donde estos proyectos mueren. Mejor
     * permitir la corrección dejando registro de quién y por qué.
     */
    public function ajustarLote(Request $request, Lote $lote): JsonResponse
    {
        if (! config('inventario.permitir_ajuste_en_venta', true)) {
            return response()->json(['message' => 'El ajuste desde el punto de venta esta desactivado.'], 403);
        }

        $datos = $request->validate([
            'cantidad' => ['required', 'integer', 'min:0'],
            'motivo'   => ['required', 'string', 'min:5', 'max:255'],
        ]);

        $movimiento = DB::transaction(function () use ($lote, $datos, $request) {
            $producto = Producto::whereKey($lote->producto_id)->lockForUpdate()->first();

            return $this->inventario->ajustar(
                producto: $producto,
                lote: $lote,
                nuevaCantidad: (int) $datos['cantidad'],
                motivo: $datos['motivo'],
                usuarioId: $request->user()?->id,
            );
        });

        return response()->json([
            'message' => 'Stock ajustado y registrado.',
            'data'    => [
                'lote_id'         => $lote->id,
                'cantidad_actual' => $lote->fresh()->cantidad_actual,
                'diferencia'      => $movimiento->cantidad,
            ],
        ]);
    }
}
