<?php

namespace App\Http\Controllers;

use App\Jobs\EnviarComprobanteASunat;
use App\Models\ComprobanteElectronico;
use App\Models\Pedido;
use App\Services\ComprobanteService;
use App\Services\NombreArchivoSunat;
use App\Services\Sunat\ConstanciaRecepcion;
use App\Services\Sunat\EnvioComprobante;
use App\Services\Sunat\RepresentacionImpresa;
use App\Services\Sunat\RespaldoComprobante;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class FacturacionController extends Controller
{
    public function __construct(
        private readonly ComprobanteService $comprobantes,
        private readonly NombreArchivoSunat $nombres,
        private readonly ConstanciaRecepcion $constancias,
        private readonly RepresentacionImpresa $representacion,
        private readonly EnvioComprobante $envio,
        private readonly RespaldoComprobante $respaldo,
    )
    {
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'desde'    => ['nullable', 'date_format:Y-m-d'],
            'hasta'    => ['nullable', 'date_format:Y-m-d'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ComprobanteElectronico::query()
            ->with(['pedido.usuario'])
            ->orderByDesc('fecha_emision');

        if ($request->filled('q')) {
            $search = trim((string) $request->input('q'));
            $query->where(function ($inner) use ($search) {
                // La busqueda por numero de comprobante se resuelve sobre las columnas
                // 'serie' y 'numero' por separado, sin funciones especificas del motor:
                // CONCAT y LPAD no existen en SQLite y rompian esta consulta en ejecucion.
                $this->aplicarBusquedaPorNumero($inner, $search);

                $inner->orWhere('cliente_nombre', 'like', "%{$search}%")
                    ->orWhere('cliente_documento', 'like', "%{$search}%")
                    ->orWhereHas('pedido', function ($pedidoQuery) use ($search) {
                        $pedidoQuery->where('id', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('tipo_comprobante') && $request->input('tipo_comprobante') !== 'all') {
            $query->where('tipo_comprobante', $request->input('tipo_comprobante'));
        }

        if ($request->filled('estado_sunat') && $request->input('estado_sunat') !== 'all') {
            $query->where('estado_sunat', $request->input('estado_sunat'));
        }

        if (! empty($validated['desde'])) {
            $desde = Carbon::createFromFormat('Y-m-d', $validated['desde'], 'America/Lima')->startOfDay();
            $query->where('fecha_emision', '>=', $desde);
        }

        if (! empty($validated['hasta'])) {
            $hasta = Carbon::createFromFormat('Y-m-d', $validated['hasta'], 'America/Lima')->endOfDay();
            $query->where('fecha_emision', '<=', $hasta);
        }

        $shouldPaginate = $request->has('page') || $request->has('per_page') || $request->boolean('paginate');
        if ($shouldPaginate) {
            $conteos = (clone $query)
                ->reorder()
                ->selectRaw("
                    COUNT(*) AS total,
                    SUM(CASE WHEN estado_sunat = 'aceptada' THEN 1 ELSE 0 END) AS aceptadas,
                    SUM(CASE WHEN estado_sunat = 'pendiente' THEN 1 ELSE 0 END) AS pendientes,
                    SUM(CASE WHEN estado_sunat = 'rechazada' THEN 1 ELSE 0 END) AS rechazadas,
                    SUM(CASE WHEN estado_sunat = 'observada' THEN 1 ELSE 0 END) AS observadas,
                    SUM(CASE WHEN estado_sunat = 'en_proceso' THEN 1 ELSE 0 END) AS en_proceso
                ")
                ->first();

            $result = $query->paginate(max(1, min((int) ($validated['per_page'] ?? 20), 100)));
            $result->getCollection()->transform(fn ($doc) => $this->transformDoc($doc));

            return response()->json(array_merge($result->toArray(), [
                'resumen' => [
                    'total'      => (int) ($conteos->total ?? 0),
                    'aceptadas'  => (int) ($conteos->aceptadas ?? 0),
                    'pendientes' => (int) ($conteos->pendientes ?? 0),
                    'rechazadas' => (int) ($conteos->rechazadas ?? 0),
                    'observadas' => (int) ($conteos->observadas ?? 0),
                    'en_proceso' => (int) ($conteos->en_proceso ?? 0),
                ],
            ]));
        }

        $result = $query->get();

        return $result->map(fn ($doc) => $this->transformDoc($doc));
    }

    public function generarDesdePedidos(Request $request)
    {
        $pedidos = Pedido::query()
            ->whereDoesntHave('comprobanteElectronico')
            ->with(['usuario', 'pedidoDetalles'])
            ->orderBy('id')
            ->limit(max(1, min((int) $request->input('limit', 200), 500)))
            ->get();

        $created = 0;
        foreach ($pedidos as $pedido) {
            if ($this->crearComprobanteParaPedido($pedido)->wasRecentlyCreated) {
                $created++;
            }
        }

        return response()->json([
            'message' => 'Comprobantes generados correctamente.',
            'created' => $created,
        ]);
    }

    /**
     * Envía el comprobante y espera la respuesta.
     *
     * Idempotente: un comprobante ya aceptado u observado no se reenvía, y
     * un segundo clic mientras el primero sigue en vuelo recibe 409 en vez de
     * disparar otro envío. La regla vive en EnvioComprobante.
     */
    public function enviarSunat(Request $request, string $id)
    {
        $validated = $request->validate([
            'force_status' => ['nullable', 'in:aceptada,rechazada'],
        ]);

        [$accion, $doc] = $this->envio->enviar($id, $validated['force_status'] ?? null);

        if ($accion === EnvioComprobante::YA_RESUELTO) {
            return response()->json([
                'message' => 'El comprobante ya fue aceptado por SUNAT; no se reenvia.',
                'documento' => $this->transformDoc($doc->fresh('pedido.usuario')),
            ], 200);
        }

        if ($accion === EnvioComprobante::EN_CURSO) {
            return response()->json([
                'message' => 'El comprobante ya se esta enviando a SUNAT. Espera el resultado antes de reintentar.',
                'documento' => $this->transformDoc($doc->fresh('pedido.usuario')),
            ], 409);
        }

        $aceptado = in_array($doc->estado_sunat, EnvioComprobante::ESTADOS_FINALES, true);

        return response()->json([
            'message' => match (true) {
                $aceptado => 'Documento aceptado por SUNAT.',
                $doc->estado_sunat === 'pendiente' => 'SUNAT no respondio; el envio queda pendiente de reintento.',
                default => 'Documento rechazado por SUNAT.',
            },
            'documento' => $this->transformDoc($doc->fresh('pedido.usuario')),
        ]);
    }

    /**
     * Encola el envio del comprobante al operador de servicios electronicos.
     *
     * Devuelve de inmediato con estado "en_proceso": la latencia del proveedor
     * externo deja de bloquear al usuario. El desenlace lo escribe el trabajo
     * en cola y el consumidor lo consulta releyendo el documento.
     */
    public function encolarEnvioSunat(Request $request, string $id)
    {
        $doc = ComprobanteElectronico::findOrFail($id);

        $validated = $request->validate([
            'force_status' => ['nullable', 'in:aceptada,rechazada'],
        ]);

        if (in_array($doc->estado_sunat, EnvioComprobante::ESTADOS_FINALES, true)) {
            return response()->json([
                'message' => 'El comprobante ya fue aceptado por SUNAT; no se reenvia.',
                'documento' => $this->transformDoc($doc),
            ], 200);
        }

        EnviarComprobanteASunat::dispatch($doc->id, $validated['force_status'] ?? null);

        return response()->json([
            'message' => 'Envio encolado. El estado se actualizara al resolverse.',
            'documento' => $this->transformDoc($doc),
        ], 202);
    }

    /**
     * El comprobante llega inyectado por la ruta, no buscado por id dentro del
     * metodo. La diferencia importa: asi la autorizacion (`can('view')`) puede
     * decidir ANTES de entrar aqui, sobre el modelo ya resuelto. Mientras el
     * controlador hacia `findOrFail($id)` por su cuenta, no habia forma de que
     * nadie comprobara de quien era el documento, y no la habia.
     */
    public function descargarXml(ComprobanteElectronico $comprobante)
    {
        /* El XML firmado es el comprobante: se entrega tal cual salió hacia
           la SUNAT, desde la base, que sobrevive a los despliegues. */
        $firmado = $this->respaldo->xmlFirmado($comprobante);

        if ($firmado !== null) {
            return response($firmado, 200, [
                'Content-Type' => 'application/xml; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename=' . $this->nombres->xml($comprobante),
                'X-Documento-Firmado' => 'si',
                'X-Documento-Sha256' => (string) $comprobante->xml_firmado_sha256,
            ]);
        }

        /* Declarado ante la SUNAT pero sin XML guardado (los enviados por el
           microservicio antes de que lo devolviera, como la B001-12): no se
           fabrica uno nuevo, porque no sería el que la SUNAT recibió. */
        if (! blank($comprobante->cdr_zip_base64) || ! blank($comprobante->cdr_path)) {
            return response()->json([
                'message' => 'El XML firmado de este comprobante no se conservo. La constancia de recepcion (CDR) si esta disponible.',
                'estado_sunat' => $comprobante->estado_sunat,
            ], 404);
        }

        // Sin envío real (modo simulado): representación interna, sin firma.
        $doc = $comprobante->load('pedido.usuario');

        $xmlContent = $this->buildXml($doc);

        /* El nombre sigue la convencion de la SUNAT —RUC, tipo, serie y
           correlativo— aunque el envio todavia sea simulado. Ver
           docs/FACTURACION-SUNAT.md: adoptarla ahora es gratis, y renombrar
           despues archivos de los que ya dependen registros guardados, no. */
        $fileName = $this->nombres->xml($doc);
        $relativePath = 'facturacion/xml/' . $fileName;

        Storage::disk('local')->put($relativePath, $xmlContent);

        $doc->xml_path = $relativePath;
        $doc->save();

        return response($xmlContent, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename=' . $fileName,
            'X-Documento-Firmado' => 'no',
        ]);
    }

    /**
     * Constancia de recepción de un comprobante.
     *
     * GET /api/facturacion/documentos/{comprobante}/cdr
     *
     * Devuelve el ZIP tal como llegó. Es el documento que hay que poder
     * enseñar cuando alguien pregunta si una boleta se declaró, y por eso se
     * entrega íntegro y no una lectura resumida: el resumen ya está en
     * `sunat_response`, pero un resumen no prueba nada.
     */
    public function descargarCdr(ComprobanteElectronico $comprobante)
    {
        $contenido = $this->constancias->contenido($comprobante);

        if ($contenido === null) {
            return response()->json([
                'message' => 'Este comprobante todavía no tiene constancia de recepción.',
                'estado_sunat' => $comprobante->estado_sunat,
            ], 404);
        }

        return response($contenido, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename=' . $this->constancias->nombreDescarga($comprobante),
        ]);
    }

    /**
     * Representación impresa del comprobante.
     *
     * El controlador solo entrega: qué se imprime y cómo cuadra lo decide
     * `RepresentacionImpresa`, para que la misma composición sirva el día que
     * el PDF se adjunte a un correo o se guarde junto al XML.
     */
    /**
     * Campos del QR de la representación impresa, para que el panel lo dibuje
     * en el navegador sin pedir una imagen a ningún servicio externo.
     */
    public function datosQr(ComprobanteElectronico $comprobante)
    {
        $campos = $this->representacion->camposQr($comprobante);

        return response()->json([
            'campos' => $campos,
            'cadena' => implode('|', array_values($campos)),
            'numero' => $campos['serie'].'-'.$campos['correlativo'],
        ]);
    }

    /**
     * Datos del ticket térmico (80 o 58 mm): emisor, comprobante, cliente,
     * ítems, totales, importe en letras, medio de pago, campos del QR, ancho
     * y cola de impresión. El panel arma con ellos la vista previa y la caja
     * los imprime; las cifras son las mismas que las del PDF.
     */
    public function datosTicket(ComprobanteElectronico $comprobante)
    {
        return response()->json($this->representacion->ticket($comprobante));
    }

    public function descargarPdf(ComprobanteElectronico $comprobante)
    {
        return $this->representacion->pdf($comprobante)
            ->download($this->representacion->nombreDeArchivo($comprobante));
    }

    /**
     * Filtra por numero de comprobante sin depender de funciones propietarias del motor.
     *
     * Acepta tres formas de busqueda: "B001-00000012", "B001" o "12".
     */
    private function aplicarBusquedaPorNumero($query, string $search): void
    {
        $termino = strtoupper(trim($search));

        // Formato completo "SERIE-NUMERO": se separa y se compara columna por columna.
        if (preg_match('/^([A-Z0-9]{1,4})\s*-\s*0*(\d+)$/', $termino, $partes)) {
            $query->where(function ($q) use ($partes) {
                $q->where('serie', $partes[1])
                    ->where('numero', (int) $partes[2]);
            });

            return;
        }

        // Solo digitos: se busca por numero correlativo exacto.
        if (preg_match('/^0*(\d+)$/', $termino, $partes)) {
            $query->where('numero', (int) $partes[1]);

            return;
        }

        // Cualquier otro texto: se interpreta como serie parcial.
        $query->where('serie', 'like', "%{$termino}%");
    }

    /**
     * Crea el comprobante delegando la reserva del correlativo en
     * `ComprobanteService`, que es el único sitio que la hace (serie bloqueada
     * dentro de la transacción; ver docs/planes/bloque3-correlativo-y-ubl.md).
     * Aquí sólo se conservan las reglas propias de esta ruta: el tipo se decide
     * por el importe y el cliente sale del usuario del pedido.
     */
    private function crearComprobanteParaPedido(Pedido $pedido): ComprobanteElectronico
    {
        /* Los datos del cliente salen del pedido (lo que se escribió en la
           venta) y, si no hay, de su cuenta; el tipo, de su documento. Antes
           se usaba la cuenta aunque el POS hubiera registrado un RUC, y el
           total ≥ S/ 700 convertía la venta en factura: una venta con RUC
           salía boleta sin documento y una grande sin RUC, factura inválida. */
        return $this->comprobantes->emitir($pedido, null, [
            'total'         => $this->resolvePedidoTotal($pedido),
            'fecha_emision' => $pedido->fecha_pedido ?? now(),
        ]);
    }

    private function resolvePedidoTotal(Pedido $pedido): float
    {
        if ($pedido->total !== null) {
            return (float) $pedido->total;
        }

        $detalleTotal = $pedido->pedidoDetalles->sum(function ($detalle) {
            $cantidad = (float) ($detalle->cantidad ?? 0);
            $precio = (float) ($detalle->precio ?? 0);
            return $cantidad * $precio;
        });

        return (float) $detalleTotal;
    }

    private function transformDoc(ComprobanteElectronico $doc): array
    {
        return [
            'id' => $doc->id,
            'orderId' => $doc->pedido_id,
            'number' => sprintf('%s-%08d', $doc->serie, $doc->numero),
            'type' => $doc->tipo_comprobante,
            'customerName' => $doc->cliente_nombre,
            'customerDoc' => $doc->cliente_documento ?: 'Sin documento',
            'total' => (float) $doc->total,
            'sunatStatus' => $doc->estado_sunat,
            'sunatCode' => $doc->codigo_respuesta_sunat,
            'sunatTicket' => $doc->sunat_ticket,
            'sunatMessage' => $doc->mensaje_sunat,
            'commissionAmount' => (float) ($doc->monto_comision ?? 0),
            'commissionStatus' => (string) ($doc->estado_comision ?? 'sin_comision'),
            'issuedAt' => optional($doc->fecha_emision)->toDateTimeString(),
            'sentAt' => optional($doc->fecha_envio_sunat)->toDateTimeString(),
        ];
    }

    private function buildXml(ComprobanteElectronico $doc): string
    {
        $issuedAt = optional($doc->fecha_emision)->format('Y-m-d H:i:s') ?? now()->format('Y-m-d H:i:s');
        $safeName = htmlspecialchars((string) $doc->cliente_nombre, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $safeDoc = htmlspecialchars((string) ($doc->cliente_documento ?: ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<ComprobanteElectronico>\n"
            . "  <Numero>" . sprintf('%s-%08d', $doc->serie, $doc->numero) . "</Numero>\n"
            . "  <Tipo>" . $doc->tipo_comprobante . "</Tipo>\n"
            . "  <PedidoId>{$doc->pedido_id}</PedidoId>\n"
            . "  <ClienteNombre>{$safeName}</ClienteNombre>\n"
            . "  <ClienteDocumento>{$safeDoc}</ClienteDocumento>\n"
            . "  <Total>" . number_format((float) $doc->total, 2, '.', '') . "</Total>\n"
            . "  <EstadoSunat>{$doc->estado_sunat}</EstadoSunat>\n"
            . "  <FechaEmision>{$issuedAt}</FechaEmision>\n"
            . "</ComprobanteElectronico>\n";
    }
}
