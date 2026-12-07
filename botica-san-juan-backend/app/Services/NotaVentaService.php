<?php

namespace App\Services;

use App\Models\Pedido;
use App\Models\SerieComprobante;
use App\Services\Sunat\ImporteEnLetras;
use Illuminate\Support\Facades\DB;

/**
 * Nota de venta del mostrador.
 * ---------------------------------------------------------------------------
 * Es la venta que el cliente no necesita con boleta: descuenta stock por
 * FEFO y entra a la caja igual que cualquier otra, pero NO es un comprobante
 * de pago. No se firma, no va a la SUNAT y no aparece en Facturación como
 * pendiente. Solo se numera (NV01-0000001) y se imprime.
 *
 * El número sale de una fila de `series_comprobante` bloqueada dentro de la
 * transacción de la venta, como la B001: si la venta se revierte, el número
 * se revierte con ella y no quedan huecos.
 */
class NotaVentaService
{
    public const SERIE = 'NV01';

    public const TIPO = 'nota_venta';

    public const DENOMINACION = 'NOTA DE VENTA';

    /** Siete dígitos: es como el sistema anterior numeraba sus notas. */
    public const DIGITOS = 7;

    private const MEDIOS = [
        'efectivo'      => 'Efectivo',
        'tarjeta'       => 'Tarjeta',
        'yape'          => 'Yape',
        'plin'          => 'Plin',
        'transferencia' => 'Transferencia',
        'mixto'         => 'Mixto',
    ];

    public function __construct(
        private readonly DatosFiscales $fiscales,
        private readonly DesgloseFiscalService $fiscal,
        private readonly ImporteEnLetras $letras,
    ) {
    }

    /**
     * Da a la venta su número de nota. Idempotente: una venta que ya lo
     * tiene lo conserva.
     */
    public function asignar(Pedido $pedido): Pedido
    {
        if ($pedido->nota_venta_numero !== null) {
            return $pedido;
        }

        return DB::transaction(function () use ($pedido) {
            $fila = SerieComprobante::bloquear(self::SERIE, self::TIPO);

            /* Igual que en las boletas: nunca por debajo de lo ya numerado,
               por si el contador quedó atrás tras restaurar un respaldo. */
            $maximo = (int) Pedido::where('nota_venta_serie', self::SERIE)->max('nota_venta_numero');
            $numero = max((int) $fila->ultimo_numero, $maximo) + 1;

            $fila->ultimo_numero = $numero;
            $fila->save();

            $pedido->forceFill([
                'nota_venta_serie'  => self::SERIE,
                'nota_venta_numero' => $numero,
            ])->save();

            return $pedido;
        });
    }

    public static function identificador(?string $serie, ?int $numero): ?string
    {
        if ($serie === null || $numero === null) {
            return null;
        }

        return $serie.'-'.str_pad((string) $numero, self::DIGITOS, '0', STR_PAD_LEFT);
    }

    /** Lo que la caja necesita saber de la nota recién emitida. */
    public function resumen(Pedido $pedido): ?array
    {
        $identificador = self::identificador($pedido->nota_venta_serie, $pedido->nota_venta_numero);
        if ($identificador === null) {
            return null;
        }

        return [
            'tipo'          => self::TIPO,
            'serie'         => $pedido->nota_venta_serie,
            'numero'        => $identificador,
            'identificador' => $identificador,
            'total'         => (float) $pedido->total,
        ];
    }

    /**
     * Datos del ticket térmico, con la misma forma que el de una boleta para
     * que el panel lo imprima con la misma plantilla, pero sin QR: una nota
     * de venta no se consulta en la SUNAT.
     *
     * @return array<string, mixed>
     */
    public function ticket(Pedido $pedido): array
    {
        $pedido->loadMissing(['detalles.producto', 'vendedor', 'pagos']);
        $emisor = $this->fiscales->todos();
        $fecha = $pedido->fecha ?? $pedido->created_at ?? now();

        $desglose = $this->fiscal->repartir(
            (float) $pedido->subtotal_gravado + (float) $pedido->igv,
            (float) $pedido->subtotal_exonerado,
            (float) $pedido->subtotal_inafecto,
        );

        $documento = trim((string) $pedido->cliente_documento);
        $etiqueta = match ($pedido->cliente_tipo_documento) {
            'dni'   => 'DNI',
            'ruc'   => 'RUC',
            'ce'    => 'CARNÉ DE EXTRANJERÍA',
            default => $documento === '' ? 'SIN DOCUMENTO' : 'DOCUMENTO',
        };
        $medio = strtolower(trim((string) $pedido->medio_pago));
        $identificador = (string) self::identificador($pedido->nota_venta_serie, $pedido->nota_venta_numero);

        return [
            'emisor' => [
                'ruc'              => $emisor['ruc'],
                'razon_social'     => $emisor['razon_social'],
                'nombre_comercial' => $emisor['nombre_comercial'],
                'direccion'        => $emisor['direccion'],
                'telefono'         => $emisor['telefono'],
                'email'            => $emisor['correo'],
                'horario'          => $emisor['horario'],
                'lema'             => DatosFiscales::LEMA,
            ],
            'comprobante' => [
                'tipo'          => self::TIPO,
                'denominacion'  => self::DENOMINACION,
                'serie'         => (string) $pedido->nota_venta_serie,
                'numero'        => str_pad((string) $pedido->nota_venta_numero, self::DIGITOS, '0', STR_PAD_LEFT),
                'identificador' => $identificador,
                'fecha_emision' => $fecha->format('d/m/Y'),
                'hora_emision'  => $fecha->format('H:i'),
                'medio_pago'    => self::MEDIOS[$medio] ?? ($medio !== '' ? ucfirst($medio) : 'No registrado'),
            ],
            'cliente' => [
                'tipo_documento'     => $documento === '' ? '-' : (string) $pedido->cliente_tipo_documento,
                'etiqueta_documento' => $etiqueta,
                'numero_documento'   => $documento !== '' ? $documento : '-',
                'nombre'             => trim((string) $pedido->cliente_nombre) ?: 'Cliente sin identificar',
            ],
            'items' => $pedido->detalles->map(fn ($d) => [
                'codigo'          => trim((string) ($d->producto->codigo_barras ?? '')) ?: (string) $d->producto_id,
                'descripcion'     => trim(($d->producto->nombre ?? 'Producto').' '.($d->producto->concentracion ?? '')),
                'cantidad'        => $d->cantidad,
                'unidad'          => mb_strtoupper((string) ($d->unidad_venta ?: 'unidad')),
                'precio_unitario' => (float) $d->precio_unitario,
                'importe'         => (float) $d->subtotal,
            ])->values()->all(),
            'totales' => [
                'gravada'        => $desglose['subtotal_gravado'],
                'exonerada'      => $desglose['subtotal_exonerado'],
                'inafecta'       => $desglose['subtotal_inafecto'],
                'igv'            => $desglose['igv'],
                'porcentaje_igv' => $this->fiscales->igv(),
                'total'          => $desglose['total'],
            ],
            'importe_en_letras' => $this->letras->leyenda($desglose['total']),
            'qr'                => null,
            'leyenda'           => 'Documento interno. No es comprobante de pago.',
            'consulta'          => null,
            'cajero'            => trim((string) $pedido->vendedor?->nombre) ?: null,
            'pagos'             => $pedido->pagos->sortBy('id')->map(fn ($p) => [
                'medio'    => strtolower((string) $p->medio),
                'etiqueta' => self::MEDIOS[strtolower((string) $p->medio)] ?? ucfirst((string) $p->medio),
                'monto'    => (float) $p->monto,
                'recibido' => $p->monto_recibido !== null ? (float) $p->monto_recibido : null,
                'vuelto'   => $p->vuelto !== null ? (float) $p->vuelto : null,
            ])->values()->all(),
            'ancho_ticket'      => $emisor['ancho_ticket'],
            'impresora_termica' => $emisor['impresora_termica'] !== '' ? $emisor['impresora_termica'] : null,
        ];
    }
}
