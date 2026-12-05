<?php

declare(strict_types=1);

namespace App;

/**
 * Campos del XML firmado en la respuesta al backend.
 * ---------------------------------------------------------------------------
 * El hash se calcula sobre los MISMOS bytes que se codifican en base64: así el
 * backend puede comprobar, al decodificar, que recibió íntegro lo que salió
 * hacia la SUNAT. Sin XML (el envío ni siquiera llegó a firmarse) no se
 * devuelve nada: un campo vacío se confundiría con un documento vacío.
 */
final class Firmado
{
    /** @return array{xml_firmado_base64?: string, xml_firmado_sha256?: string} */
    public static function campos(?string $xml): array
    {
        if ($xml === null || $xml === '') {
            return [];
        }

        return [
            'xml_firmado_base64' => base64_encode($xml),
            'xml_firmado_sha256' => hash('sha256', $xml),
        ];
    }
}
