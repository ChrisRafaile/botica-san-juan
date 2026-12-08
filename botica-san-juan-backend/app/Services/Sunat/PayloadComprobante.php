<?php

namespace App\Services\Sunat;

use App\Models\ComprobanteElectronico;
use App\Models\Producto;
use App\Services\DatosFiscales;
use App\Services\DesgloseFiscalService;

/**
 * Arma el payload que el backend envía al microservicio de facturación.
 * ---------------------------------------------------------------------------
 * POR QUE EN UN SOLO SITIO
 *
 * El trabajo en cola y el controlador mandaban, cada uno por su lado, el mismo
 * arreglo plano (serie, número, total…). En cuanto hubo que añadir el detalle
 * por línea, mantener dos copias era pedir que una se quedara atrás. Esta clase
 * es la única que sabe cómo se ve un comprobante para el firmante.
 *
 * EL VALOR UNITARIO VA SIN IGV
 *
 * Los precios de botica YA incluyen el IGV (precio de venta al público). El UBL,
 * en cambio, declara el valor unitario SIN IGV y lo añade aparte. Para las
 * líneas gravadas se extrae con la misma regla que `DesgloseFiscalService`
 * —base = precio / (1 + tasa)— y se conserva precisión para que, al volver a
 * sumar el IGV, el total cuadre con lo que pagó el cliente. Las exoneradas e
 * inafectas van tal cual: su precio ya es el importe final.
 *
 * LA AFECTACION ES LA CONGELADA EN LA LINEA
 *
 * Se usa `pedido_detalle.tipo_afectacion_igv`, la foto tomada el día de la
 * venta, no la del producto hoy: una boleta ya emitida debe seguir declarando
 * lo que declaró aunque mañana cambie la lista de exonerados.
 *
 * EL EMISOR VIAJA EN CADA ENVIO
 *
 * El RUC y la razón social salen de los datos fiscales (Configuración), los
 * mismos que imprimen el PDF, el QR y el ticket. El firmante los usa para el
 * XML y comprueba que el RUC coincida con el de su usuario SOL: así el RUC
 * declarado y el impreso no pueden separarse sin que el envío se detenga.
 */
class PayloadComprobante
{
    /** Catálogo 06: «DOC.TRIB.NO.DOM.SIN.RUC», el de clientes varios. */
    public const SIN_DOCUMENTO = '0';

    public function __construct(
        private readonly DesgloseFiscalService $desglose,
        private readonly DatosFiscales $fiscales,
    ) {
    }

    /** @return array<string, mixed> */
    public function desde(ComprobanteElectronico $comprobante): array
    {
        $comprobante->loadMissing('pedido.detalles.producto');
        $tasa = $this->desglose->tasa();

        $lineas = [];
        foreach ($comprobante->pedido?->detalles ?? [] as $detalle) {
            $afectacion = $detalle->tipo_afectacion_igv
                ?: ($detalle->producto?->tipo_afectacion_igv ?? Producto::GRAVADO);

            $precioConIgv = (float) $detalle->precio_unitario;
            $gravado = $afectacion === Producto::GRAVADO;

            $valorUnitario = ($gravado && $tasa > 0)
                ? round($precioConIgv / (1 + $tasa), 6)
                : round($precioConIgv, 6);

            $lineas[] = [
                'codigo' => $this->codigo($detalle->producto),
                'descripcion' => $this->descripcion($detalle->producto),
                'cantidad' => (int) $detalle->cantidad,
                'valor_unitario' => $valorUnitario,
                'afectacion' => $afectacion,
                'unidad' => 'NIU',
            ];
        }

        $emisor = $this->fiscales->todos();

        return [
            'emisor' => [
                'ruc' => $emisor['ruc'],
                'razon_social' => $emisor['razon_social'],
                'nombre_comercial' => $emisor['nombre_comercial'],
                'direccion' => $emisor['direccion'],
            ],
            'tipo_comprobante' => $comprobante->tipo_comprobante,
            'serie' => $comprobante->serie,
            'numero' => $comprobante->numero,
            'cliente_nombre' => $comprobante->cliente_nombre,
            'cliente_documento' => $comprobante->cliente_documento,
            'cliente_tipo_doc' => $this->tipoDocumentoCliente($comprobante),
            'total' => (float) $comprobante->total,
            /* Con su desfase (-05:00): así el servicio no depende de su propia zona. */
            'fecha_emision' => optional($comprobante->fecha_emision)->toIso8601String(),
            /* Sin detalle (p. ej. un comprobante heredado sin pedido con
               líneas) el arreglo va vacío y el microservicio degrada a una
               línea a partir del total: nunca se queda sin algo que enviar. */
            'lineas' => $lineas,
        ];
    }

    /**
     * Tipo de documento del receptor, en el Catálogo N° 06 de la SUNAT.
     *
     * La venta de mostrador sin datos es «sin_documento»: va como '0'
     * (clientes varios), no como un DNI '00000000', que afirmaría que el
     * comprador tiene ese DNI. Sin número de documento, siempre '0', diga lo
     * que diga el tipo guardado: un DNI sin número no identifica a nadie.
     */
    private function tipoDocumentoCliente(ComprobanteElectronico $comprobante): string
    {
        if (blank($comprobante->cliente_documento)) {
            return self::SIN_DOCUMENTO;
        }

        return match ($comprobante->pedido?->cliente_tipo_documento) {
            'dni' => '1',
            'ce' => '4',
            'ruc' => '6',
            'sin_documento' => self::SIN_DOCUMENTO,
            // Sin tipo guardado, el microservicio lo deduce por la longitud.
            default => '',
        };
    }

    private function codigo(?Producto $producto): string
    {
        if ($producto === null) {
            return 'VARIOS';
        }

        return (string) ($producto->codigo_barras ?: $producto->codigo_digemid ?: $producto->id);
    }

    private function descripcion(?Producto $producto): string
    {
        if ($producto === null) {
            return 'PRODUCTO';
        }

        return trim(($producto->nombre ?? 'Producto').' '.($producto->concentracion ?? ''));
    }
}
