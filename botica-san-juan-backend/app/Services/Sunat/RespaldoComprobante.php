<?php

namespace App\Services\Sunat;

use App\Models\ComprobanteElectronico;
use App\Services\NombreArchivoSunat;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Guarda y recupera el XML firmado de un comprobante.
 * ---------------------------------------------------------------------------
 * LA BASE ES LA FUENTE, EL DISCO ES CACHE
 *
 * En Render, storage/ se borra en cada despliegue. Si el XML firmado viviera
 * solo en disco, la prueba de lo declarado desaparecería con el siguiente
 * push. Se guarda en `xml_firmado` y, además, en disco para quien inspeccione
 * el servidor; al leer, manda la base.
 *
 * EL HASH ES EL DEL XML, NO UNO INVENTADO
 *
 * `hash_documento` era sha256(serie-numero-total-hora): no identificaba nada.
 * Ahora es el SHA-256 de los bytes firmados. El microservicio manda el suyo y
 * aquí se recalcula; si no coinciden, el XML llegó alterado y queda en la
 * bitácora, pero se guarda el hash de lo recibido, que es lo que se tiene.
 */
class RespaldoComprobante
{
    private const CARPETA_XML = 'facturacion/xml';

    public function __construct(
        private readonly NombreArchivoSunat $nombres,
        private readonly ConstanciaRecepcion $constancias,
    ) {
    }

    /**
     * Asigna el XML firmado al comprobante. No guarda el modelo: lo hace quien
     * registra el envío, en la misma transacción que el estado.
     */
    public function asignarXmlFirmado(ComprobanteElectronico $comprobante, string $xml, ?string $hashDeclarado = null): void
    {
        $hash = hash('sha256', $xml);

        if ($hashDeclarado !== null && $hashDeclarado !== '' && ! hash_equals(strtolower($hashDeclarado), $hash)) {
            Log::warning('sunat.xml_firmado.hash_no_coincide', [
                'comprobante_id' => $comprobante->id,
                'declarado' => $hashDeclarado,
                'calculado' => $hash,
            ]);
        }

        $comprobante->forceFill([
            'xml_firmado' => $xml,
            'xml_firmado_sha256' => $hash,
            'hash_documento' => $hash,
        ]);

        $ruta = self::CARPETA_XML.'/'.$this->nombres->xml($comprobante);

        try {
            Storage::disk('local')->put($ruta, $xml);
            $comprobante->forceFill(['xml_path' => $ruta]);
        } catch (Throwable $e) {
            // El disco es solo caché: si falla, la base ya tiene el documento.
            Log::warning('sunat.xml_firmado.disco_no_disponible', ['comprobante_id' => $comprobante->id, 'error' => $e->getMessage()]);
        }
    }

    public function xmlFirmado(ComprobanteElectronico $comprobante): ?string
    {
        $xml = $comprobante->xml_firmado;

        return is_string($xml) && $xml !== '' ? $xml : null;
    }

    /**
     * Rellena los comprobantes cuyo CDR quedó solo dentro de `sunat_response`.
     *
     * Es lo que pasaba con el microservicio antes de este cambio: la respuesta
     * se guardaba entera y el ZIP nunca se escribía. Idempotente: solo toca
     * los que aún no tienen `cdr_zip_base64`.
     *
     * @return int Comprobantes rellenados.
     */
    public function rellenarPendientes(): int
    {
        $rellenados = 0;

        ComprobanteElectronico::query()
            ->whereNull('cdr_zip_base64')
            ->whereNotNull('sunat_response')
            ->orderBy('id')
            ->chunkById(100, function ($lote) use (&$rellenados) {
                foreach ($lote as $comprobante) {
                    if ($this->rellenarDesdeRespuesta($comprobante)) {
                        $rellenados++;
                    }
                }
            });

        return $rellenados;
    }

    public function rellenarDesdeRespuesta(ComprobanteElectronico $comprobante): bool
    {
        $cdrBase64 = self::binariosDeRespuesta($comprobante->sunat_response)['cdr_base64'];

        if ($cdrBase64 === null) {
            return false;
        }

        $zip = base64_decode($cdrBase64, true);

        if ($zip === false || $zip === '') {
            Log::warning('sunat.relleno.cdr_ilegible', ['comprobante_id' => $comprobante->id]);

            return false;
        }

        $lectura = $this->constancias->guardar($comprobante, $zip);

        $comprobante->forceFill([
            'cdr_path' => $lectura['ruta'],
            'cdr_hash' => $lectura['hash'],
            'cdr_zip_base64' => base64_encode($zip),
            'cdr_recibido_en' => $comprobante->cdr_recibido_en ?? $comprobante->fecha_envio_sunat ?? now(),
            /* La constancia firmada por la SUNAT manda sobre lo que se anotó
               al recibirla. */
            'estado_sunat' => $lectura['estado'],
            'codigo_respuesta_sunat' => $lectura['codigo'],
            'mensaje_sunat' => mb_substr($lectura['descripcion'] ?: (string) $comprobante->mensaje_sunat, 0, 250),
        ])->save();

        Log::info('sunat.relleno.cdr', [
            'comprobante_id' => $comprobante->id,
            'codigo' => $lectura['codigo'],
            'estado' => $lectura['estado'],
        ]);

        return true;
    }

    /**
     * Saca los binarios de una respuesta del microservicio, esté anidada
     * (`{ok, status, response: {cdr_base64}}`) o plana.
     *
     * @return array{cdr_base64: ?string, xml_firmado_base64: ?string, xml_firmado_sha256: ?string}
     */
    public static function binariosDeRespuesta(mixed $respuesta): array
    {
        $planos = is_array($respuesta) ? $respuesta : [];
        $anidados = is_array($planos['response'] ?? null) ? $planos['response'] : [];

        $valor = function (string $clave) use ($planos, $anidados): ?string {
            $v = $anidados[$clave] ?? $planos[$clave] ?? null;

            return is_string($v) && $v !== '' ? $v : null;
        };

        return [
            'cdr_base64' => $valor('cdr_base64'),
            'xml_firmado_base64' => $valor('xml_firmado_base64'),
            'xml_firmado_sha256' => $valor('xml_firmado_sha256'),
        ];
    }

    /**
     * La respuesta sin los binarios, para `sunat_response`: estos ya viven en
     * sus columnas y duplicarlos solo engorda la fila.
     */
    public static function sinBinarios(mixed $respuesta): mixed
    {
        if (! is_array($respuesta)) {
            return $respuesta;
        }

        foreach (['cdr_base64', 'xml_firmado_base64'] as $clave) {
            if (isset($respuesta[$clave]) && is_string($respuesta[$clave])) {
                $respuesta[$clave] = '[guardado en columna]';
            }
        }

        if (is_array($respuesta['response'] ?? null)) {
            $respuesta['response'] = self::sinBinarios($respuesta['response']);
        }

        return $respuesta;
    }
}
