<?php

declare(strict_types=1);

namespace App;

use Greenter\Model\DocumentInterface;
use Greenter\See;
use Greenter\Ws\Services\SunatEndpoints;
use RuntimeException;
use Throwable;

/**
 * Firma y envía el comprobante a la SUNAT con Greenter.
 * ---------------------------------------------------------------------------
 * UN FALLO DE TRANSPORTE NO ES UN RECHAZO
 *
 * Misma regla que el backend: si no se pudo llegar a la SUNAT o la respuesta no
 * se entiende, el estado es `pendiente` (se reintenta), no `rechazada` (se
 * corrige). Confundirlos lleva a duplicar lo aceptado o a dar por perdido lo
 * que solo tardó.
 *
 * EL CODIGO DEL CDR MANDA
 *
 *   0         aceptada
 *   100-1999  excepción (rechazo del contribuyente / sistema)
 *   2000-3999 rechazada (error en el comprobante)
 *   4000+     aceptada CON observaciones
 */
final class EnvioSunat
{
    private ?See $see = null;

    /** RUC con el que se armó `$see`: si cambia, se arma otro. */
    private ?string $rucDelSee = null;

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * El cliente de Greenter con las credenciales del RUC del documento.
     *
     * El usuario del sobre es RUC + usuario SOL, y el RUC sale del propio
     * comprobante (ver `Emisor`), no de otra variable: así el RUC del XML y
     * el del usuario que lo envía no pueden ser distintos.
     */
    private function see(string $ruc): See
    {
        if ($this->see !== null && $this->rucDelSee === $ruc) {
            return $this->see;
        }

        $pem = CertificadoLoader::cargarDesdeConfig($this->config);

        $see = new See();
        $see->setCertificate($pem);
        $see->setService(
            $this->config->ambiente() === 'produccion'
                ? SunatEndpoints::FE_PRODUCCION
                : SunatEndpoints::FE_BETA
        );
        $see->setClaveSOL(
            $ruc,
            $this->config->obligatorio('SUNAT_SOL_USUARIO'),
            $this->config->obligatorio('SUNAT_SOL_CLAVE'),
        );

        $this->rucDelSee = $ruc;

        return $this->see = $see;
    }

    /** RUC del emisor del documento; COMPANY_RUC si el documento no lo trae. */
    private function rucDe(DocumentInterface $documento): string
    {
        $ruc = method_exists($documento, 'getCompany') ? (string) $documento->getCompany()?->getRuc() : '';

        return $ruc !== '' ? $ruc : $this->config->obligatorio('COMPANY_RUC');
    }

    /** Firma y devuelve el XML UBL firmado, SIN enviarlo. Para pruebas offline. */
    public function firmar(DocumentInterface $documento): string
    {
        $xml = $this->see($this->rucDe($documento))->getXmlSigned($documento);

        if ($xml === null || $xml === '') {
            throw new RuntimeException('Greenter no devolvió XML firmado.');
        }

        return $xml;
    }

    /**
     * Envía el comprobante y traduce la respuesta al contrato que espera
     * SunatClient en el backend.
     *
     * @return array{ok:bool, status:string, code:string, message:string, ticket:null, response:array<string,mixed>}
     */
    public function enviar(DocumentInterface $documento): array
    {
        try {
            $resultado = $this->see($this->rucDe($documento))->send($documento);
        } catch (Throwable $e) {
            // No se pudo completar el viaje: pendiente, se reintenta.
            return $this->respuesta(false, 'pendiente', '', 'No se pudo enviar a la SUNAT: '.$e->getMessage(), $this->xmlFirmado());
        }

        /* El XML firmado es EL comprobante: lo que la SUNAT tiene y lo que hay
           que poder enseñar. Se devuelve siempre que exista, también en un
           rechazo, porque es la prueba de qué se mandó. Este servicio no lo
           guarda: su disco en Render se borra en cada despliegue. */
        $firmado = $this->xmlFirmado();

        if ($resultado === null) {
            return $this->respuesta(false, 'pendiente', '', 'La SUNAT no devolvió respuesta.', $firmado);
        }

        if (! $resultado->isSuccess()) {
            // SOAP fault: puede ser rechazo real o un problema de credenciales.
            $error = $resultado->getError();
            $codigo = $error?->getCode() ?? '';
            $mensaje = $error?->getMessage() ?? 'Error sin detalle de la SUNAT.';

            // Los fault de conexión/credenciales no llevan código de comprobante:
            // se tratan como pendientes para reintentar, no como rechazo.
            $status = $codigo === '' ? 'pendiente' : 'rechazada';

            return $this->respuesta(false, $status, (string) $codigo, $mensaje, $firmado);
        }

        $cdr = $resultado->getCdrResponse();
        $codigo = (int) ($cdr?->getCode() ?? -1);
        $descripcion = $cdr?->getDescription() ?? '';
        $notas = $cdr?->getNotes() ?? [];

        $status = match (true) {
            $codigo === 0 => 'aceptada',
            $codigo >= 4000 => 'observada',
            default => 'rechazada',
        };

        $zip = $resultado->getCdrZip();

        return $this->respuesta(
            ok: in_array($status, ['aceptada', 'observada'], true),
            status: $status,
            code: (string) $codigo,
            message: $descripcion,
            extra: [
                'cdr_base64' => $zip !== null ? base64_encode($zip) : null,
                'notas' => $notas,
                ...$firmado,
            ],
        );
    }

    /**
     * XML firmado del último envío y su SHA-256, calculado sobre los bytes
     * exactos que salieron hacia la SUNAT.
     *
     * @return array{xml_firmado_base64?: string, xml_firmado_sha256?: string}
     */
    private function xmlFirmado(): array
    {
        $xml = $this->see?->getLastXml();

        return Firmado::campos($xml);
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array{ok:bool, status:string, code:string, message:string, ticket:null, response:array<string,mixed>}
     */
    private function respuesta(bool $ok, string $status, string $code, string $message, array $extra = []): array
    {
        return [
            'ok' => $ok,
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'ticket' => null,
            'response' => array_merge(['status' => $status, 'code' => $code, 'message' => $message], $extra),
        ];
    }
}
