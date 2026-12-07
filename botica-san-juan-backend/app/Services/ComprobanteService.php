<?php

namespace App\Services;

use App\Exceptions\ComprobanteNoEmitibleException;
use App\Models\ComprobanteElectronico;
use App\Models\Notificacion;
use App\Models\Pedido;
use App\Models\SerieComprobante;
use App\Services\Notificaciones\Notificador;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emisión interna de boletas y facturas.
 *
 * ALCANCE DE ESTA VERSIÓN, DICHO SIN ADORNOS
 *
 * Esto **emite el comprobante dentro del sistema**: le asigna serie y número
 * correlativo, lo liga al pedido y deja los importes desglosados listos para
 * imprimir en la térmica del mostrador y para construir el XML de SUNAT.
 *
 * Lo que NO hace, y no debe presentarse como que lo hace: no firma
 * digitalmente, no genera el XML UBL, y no envía nada a SUNAT. El comprobante
 * nace con `estado_sunat = 'pendiente'`, que es exactamente lo que es. El envío
 * real vive en `SunatClient`, hoy simulado, y se conectará cuando haya
 * certificado digital y credenciales del OSE.
 *
 * QUÉ DECIDE EL TIPO DE COMPROBANTE
 *
 * Por defecto, el documento del cliente (ver `resolverTipo`):
 *
 *   RUC (11 dígitos)  → FACTURA, serie F001
 *   DNI o sin documento → BOLETA, serie B001
 *
 * En el POS el vendedor puede elegir, pero solo dentro de la regla de SUNAT:
 * una factura exige RUC y razón social, y una boleta de más de S/ 700 exige
 * identificar al comprador. Un cliente con RUC sí puede pedir boleta (compra
 * como consumidor). El total nunca convierte una boleta en factura.
 *
 * EL CORRELATIVO NO PUEDE REPETIRSE NUNCA
 *
 * Dos comprobantes con la misma serie y número es una contingencia tributaria,
 * no un detalle. La tabla tiene un índice `UNIQUE(serie, numero)` que lo
 * impide a nivel de motor; el siguiente número sale de la tabla
 * `series_comprobante`, cuya fila se bloquea (`lockForUpdate`) dentro de la
 * misma transacción que crea el comprobante, para que dos ventas simultáneas en
 * dos cajas se pongan en cola en vez de leer el mismo número. Además un UNIQUE
 * parcial sobre `pedido_id` garantiza un comprobante por pedido.
 */
class ComprobanteService
{
    public const SERIE_BOLETA  = 'B001';
    public const SERIE_FACTURA = 'F001';

    public function __construct(
        private DesgloseFiscalService $fiscal,
        private ?Notificador $notificador = null,
    ) {
    }

    /**
     * Emite el comprobante de un pedido. Idempotente: si ya tiene uno, lo
     * devuelve en vez de emitir un segundo.
     *
     * Esa idempotencia no es un lujo. Un reintento del cliente, un doble clic o
     * un reenvío de la petición no pueden producir dos comprobantes del mismo
     * pedido: eso es duplicidad tributaria.
     */
    public function emitir(Pedido $pedido, ?string $tipo = null, array $extra = []): ComprobanteElectronico
    {
        return $this->emitirConDatos(
            $pedido,
            $tipo ?? $this->resolverTipo($pedido),
            array_merge($this->datosCliente($pedido), [
                'total'         => $pedido->total,
                'fecha_emision' => now(),
            ], $extra)
        );
    }

    /**
     * Monto a partir del cual una boleta debe identificar al comprador.
     * La SUNAT lo exige para operaciones de más de S/ 700.
     */
    public const UMBRAL_BOLETA_IDENTIFICADA = 700.00;

    private const NOMBRE_SIN_IDENTIFICAR = 'Cliente sin identificar';

    /**
     * Qué comprobante corresponde a un pedido.
     *
     * Sin `$solicitado` (generación masiva, sincronización offline) decide el
     * documento: RUC de 11 dígitos → factura; cualquier otro → boleta. El total
     * NO decide nada: una venta de S/ 800 a un consumidor con DNI es boleta, y
     * una de S/ 5 a una empresa con RUC es factura.
     *
     * Con `$solicitado` (el vendedor eligió en el POS) se respeta su elección
     * si es válida. En modo estricto (POS en línea), una elección inválida
     * —o una boleta de más de S/ 700 sin documento— lanza la excepción para
     * que la venta no se registre. En modo tolerante (venta offline ya
     * ocurrida, portal, generación masiva) nada se rechaza: se cae a la regla
     * del documento y queda una advertencia en el log.
     *
     * @throws ComprobanteNoEmitibleException
     */
    public function resolverTipo(Pedido $pedido, ?string $solicitado = null, bool $estricto = false): string
    {
        $porDocumento = $this->esRuc($pedido) ? 'factura' : 'boleta';
        $solicitado ??= $porDocumento;

        $error = $this->motivoNoEmitible($pedido, $solicitado);

        if ($error === null) {
            return $solicitado;
        }

        if ($estricto) {
            throw new ComprobanteNoEmitibleException($error);
        }

        Log::warning('Comprobante solicitado no emitible; se aplica la regla del documento.', [
            'pedido_id'  => $pedido->id,
            'solicitado' => $solicitado,
            'emitido'    => $porDocumento,
            'motivo'     => $error,
        ]);

        return $porDocumento;
    }

    /**
     * Nombre y documento del comprador: los que se escribieron en la venta y,
     * si no hay, los de la cuenta del cliente (pedidos del portal).
     *
     * @return array{cliente_nombre: string, cliente_documento: ?string}
     */
    public function datosCliente(Pedido $pedido): array
    {
        $usuario = $pedido->usuario_id ? $pedido->usuario()->first() : null;

        $documento = trim((string) $pedido->cliente_documento) ?: trim((string) ($usuario->dni ?? ''));
        $nombre = trim((string) $pedido->cliente_nombre) ?: trim((string) ($usuario->nombre ?? ''));

        return [
            'cliente_nombre'    => $nombre !== '' ? $nombre : self::NOMBRE_SIN_IDENTIFICAR,
            'cliente_documento' => $documento !== '' ? $documento : null,
        ];
    }

    private function motivoNoEmitible(Pedido $pedido, string $tipo): ?string
    {
        $datos = $this->datosCliente($pedido);

        if ($tipo === 'factura') {
            if (! $this->esRuc($pedido)) {
                return 'La factura exige el RUC del cliente (11 dígitos).';
            }
            if ($datos['cliente_nombre'] === self::NOMBRE_SIN_IDENTIFICAR) {
                return 'La factura exige la razón social del cliente.';
            }

            return null;
        }

        if ($tipo === 'boleta') {
            if ((float) $pedido->total > self::UMBRAL_BOLETA_IDENTIFICADA && $datos['cliente_documento'] === null) {
                return 'Una boleta de más de S/ 700 exige el documento del cliente (DNI, C.E. o RUC).';
            }

            return null;
        }

        return "Tipo de comprobante no válido: {$tipo}.";
    }

    /**
     * Punto único de asignación de correlativo. `emitir` y la generación
     * masiva del panel de facturación pasan por aquí, cada una con sus propios
     * datos de cliente, para que exista UN solo camino que reserve números.
     *
     * Todo ocurre en una transacción corta:
     *   1. se bloquea la fila de la serie (`FOR UPDATE`): la segunda caja
     *      espera aquí y, al liberarse, lee el contador ya incrementado, sin
     *      chocar ni reintentar;
     *   2. con la serie bloqueada se comprueba si el pedido ya tiene
     *      comprobante (la otra petición pudo confirmarlo mientras esperábamos);
     *   3. se incrementa el contador y se crea el comprobante. Si el INSERT
     *      falla, el incremento se revierte con él: no hay huecos por error.
     *
     * Dentro de esta transacción no se genera XML, no se firma y no se llama a
     * SUNAT.
     *
     * @param  'boleta'|'factura'  $tipo
     * @param  array<string, mixed>  $datos  cliente_nombre, cliente_documento, total, fecha_emision
     */
    public function emitirConDatos(Pedido $pedido, string $tipo, array $datos): ComprobanteElectronico
    {
        $serie = $tipo === 'factura' ? self::SERIE_FACTURA : self::SERIE_BOLETA;

        try {
            /* El segundo argumento reintenta solo ante deadlock (40P01) o fallo
               de serialización; no hay reintento por violación de unicidad. */
            return DB::transaction(function () use ($pedido, $tipo, $serie, $datos) {
                $fila = SerieComprobante::bloquear($serie, $tipo);

                $yaEmitido = ComprobanteElectronico::where('pedido_id', $pedido->id)->first();
                if ($yaEmitido) {
                    return $yaEmitido;
                }

                /* Red de seguridad ante un contador desfasado (alguien insertó
                   comprobantes a mano o restauró un respaldo parcial): nunca se
                   emite por debajo de lo ya existente en la serie. Sólo avanza,
                   así que no puede crear duplicados. */
                $maximoReal = (int) ComprobanteElectronico::where('serie', $serie)->max('numero');
                $numero     = max($fila->ultimo_numero, $maximoReal) + 1;

                if ($maximoReal > $fila->ultimo_numero) {
                    Log::warning('Contador de serie desfasado; se corrige al máximo emitido.', [
                        'serie'         => $serie,
                        'ultimo_numero' => $fila->ultimo_numero,
                        'maximo_real'   => $maximoReal,
                    ]);
                }

                $fila->ultimo_numero = $numero;
                $fila->save();

                $comprobante = ComprobanteElectronico::create([
                    'pedido_id'         => $pedido->id,
                    'tipo_comprobante'  => $tipo,
                    'serie'             => $serie,
                    'numero'            => $numero,
                    'cliente_nombre'    => $datos['cliente_nombre'],
                    'cliente_documento' => $datos['cliente_documento'] ?? null,
                    'total'             => $datos['total'],
                    'estado_sunat'      => 'pendiente',
                    'fecha_emision'     => $datos['fecha_emision'] ?? now(),
                ]);

                $this->avisarEmision($pedido, $comprobante);

                return $comprobante;
            }, 3);
        } catch (QueryException $e) {
            /* Segunda red: si el UNIQUE parcial de `pedido_id` saltó (otra
               conexión lo confirmó entre medias), la emisión ya existe y se
               devuelve. Cualquier otro error sube tal cual. */
            if (str_contains($e->getMessage(), 'comprobantes_electronicos_pedido_id_unique_activo')) {
                $existente = ComprobanteElectronico::where('pedido_id', $pedido->id)->first();
                if ($existente) {
                    return $existente;
                }
            }

            throw $e;
        }
    }

    /**
     * Avisa al cliente dueño del pedido de que su comprobante ya existe.
     *
     * Solo si el pedido tiene cuenta: la venta de mostrador y el invitado del
     * portal no tienen bandeja donde recibirlo.
     */
    private function avisarEmision(Pedido $pedido, ComprobanteElectronico $comprobante): void
    {
        if ($pedido->usuario_id === null) {
            return;
        }

        $identificador = $comprobante->serie.'-'.str_pad((string) $comprobante->numero, 8, '0', STR_PAD_LEFT);
        $documento = $comprobante->tipo_comprobante === 'factura' ? 'factura' : 'boleta';

        ($this->notificador ?? app(Notificador::class))->aUsuario(
            (int) $pedido->usuario_id,
            Notificacion::TIPO_COMPROBANTE_EMITIDO,
            'Tu '.$documento.' '.$identificador.' está disponible',
            "Emitimos la {$documento} electrónica de tu pedido #{$pedido->id} por S/ "
                .number_format((float) $comprobante->total, 2).'.',
            '/client/comprobantes',
            Notificacion::NIVEL_INFO,
            ['pedido_id' => $pedido->id, 'comprobante_id' => $comprobante->id],
            "comprobante_emitido:{$comprobante->id}",
        );
    }

    /**
     * Factura sólo con RUC válido en forma (11 dígitos).
     *
     * No se comprueba contra SUNAT: eso exige consultar su padrón y no es
     * trabajo de esta versión. Lo que sí se hace es no emitir una factura
     * cuando el documento no puede ser un RUC, porque sería inválida de salida.
     */
    private function esRuc(Pedido $pedido): bool
    {
        /* Un DNI o un C.E. declarados no se reinterpretan como RUC por tener
           11 caracteres: decide el tipo que se eligió en la venta. */
        if (in_array($pedido->cliente_tipo_documento, ['dni', 'ce'], true)) {
            return false;
        }

        $doc = preg_replace('/\D/', '', (string) $this->datosCliente($pedido)['cliente_documento']);

        return strlen((string) $doc) === 11;
    }

    /**
     * Los datos del comprobante listos para imprimir o para armar el XML.
     *
     * Se devuelven en un solo sitio para que la térmica del mostrador y el
     * futuro XML de SUNAT partan de las MISMAS cifras. Si cada uno las
     * recalculara por su cuenta, acabarían discrepando — es el mismo error que
     * el IGV duplicado entre el portal y la venta, y por eso los importes salen
     * de `DesgloseFiscalService` y no de una suma hecha aquí.
     *
     * @return array<string, mixed>
     */
    public function datosParaImpresion(ComprobanteElectronico $comprobante): array
    {
        $pedido = $comprobante->pedido()->with('detalles.producto')->first();

        $desglose = $this->fiscal->repartir(
            (float) $pedido->subtotal_gravado + (float) $pedido->igv,
            (float) $pedido->subtotal_exonerado,
            (float) $pedido->subtotal_inafecto,
        );

        return [
            'comprobante' => [
                'tipo'          => $comprobante->tipo_comprobante,
                'serie'         => $comprobante->serie,
                /* Ocho dígitos con ceros a la izquierda: es el formato que
                   exige SUNAT y el que espera leer quien archiva en papel. */
                'numero'        => str_pad((string) $comprobante->numero, 8, '0', STR_PAD_LEFT),
                'identificador' => $comprobante->serie.'-'.str_pad((string) $comprobante->numero, 8, '0', STR_PAD_LEFT),
                'fecha_emision' => $comprobante->fecha_emision?->toIso8601String(),
                'estado_sunat'  => $comprobante->estado_sunat,
            ],
            'cliente' => [
                'nombre'         => $comprobante->cliente_nombre,
                'documento'      => $comprobante->cliente_documento,
                'tipo_documento' => $pedido->cliente_tipo_documento,
                'telefono'       => $pedido->cliente_telefono,
            ],
            'items' => $pedido->detalles->map(fn ($d) => [
                /* El código de barras si lo tiene; si no, el interno. */
                'codigo'          => trim((string) ($d->producto->codigo_barras ?? '')) ?: (string) $d->producto_id,
                'descripcion'     => trim(($d->producto->nombre ?? 'Producto').' '.($d->producto->concentracion ?? '')),
                'unidad_venta'    => $d->unidad_venta,
                'cantidad'        => $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
                'subtotal'        => (float) $d->subtotal,
                'afectacion_igv'  => $d->tipo_afectacion_igv,
            ])->all(),
            'totales' => [
                'subtotal_gravado'   => $desglose['subtotal_gravado'],
                'subtotal_exonerado' => $desglose['subtotal_exonerado'],
                'subtotal_inafecto'  => $desglose['subtotal_inafecto'],
                'igv'                => $desglose['igv'],
                'tasa_igv'           => $desglose['tasa_igv'],
                'total'              => $desglose['total'],
            ],
            /* La leyenda es obligatoria en el comprobante impreso. */
            'leyenda' => 'Los precios incluyen IGV.',
        ];
    }
}
