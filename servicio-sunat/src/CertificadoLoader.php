<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Carga el certificado del emisor y lo entrega como PEM, que es lo que Greenter
 * firma.
 * ---------------------------------------------------------------------------
 * Acepta un .p12/.pfx (lo que entrega una entidad certificadora) o un .pem ya
 * convertido. El .p12 se abre con su clave y se vuelca a PEM en memoria: la
 * clave privada no se escribe nunca a disco en claro.
 */
final class CertificadoLoader
{
    /** Devuelve el PEM (certificado + clave privada) listo para Greenter. */
    public static function pem(string $ruta, string $clave): string
    {
        $ruta = self::resolver($ruta);

        if (! is_file($ruta)) {
            throw new RuntimeException("No se encontró el certificado en: {$ruta}");
        }

        $contenido = (string) file_get_contents($ruta);
        $ext = strtolower((string) pathinfo($ruta, PATHINFO_EXTENSION));

        if ($ext === 'pem') {
            if (! str_contains($contenido, 'PRIVATE KEY') || ! str_contains($contenido, 'CERTIFICATE')) {
                throw new RuntimeException('El .pem debe contener la clave privada Y el certificado.');
            }

            return $contenido;
        }

        // .p12 / .pfx
        $almacen = [];
        if (! openssl_pkcs12_read($contenido, $almacen, $clave)) {
            throw new RuntimeException(
                'No se pudo abrir el .p12: clave incorrecta o archivo dañado. '
                .'(OpenSSL: '.openssl_error_string().')'
            );
        }

        $pem = ($almacen['pkey'] ?? '').($almacen['cert'] ?? '');

        if (! str_contains($pem, 'PRIVATE KEY') || ! str_contains($pem, 'CERTIFICATE')) {
            throw new RuntimeException('El .p12 no contenía clave privada y certificado utilizables.');
        }

        return $pem;
    }

    /**
     * Una ruta relativa se resuelve contra la raíz del microservicio (la carpeta
     * del .env), no contra el directorio de trabajo del proceso. El servidor
     * embebido de PHP mueve ese directorio según la petición, así que un
     * `../cert.p12` dejaba de encontrarse; anclarlo a la raíz hace que la misma
     * configuración funcione desde cualquier CWD.
     */
    private static function resolver(string $ruta): string
    {
        if ($ruta === '') {
            return $ruta;
        }

        $esAbsoluta = $ruta[0] === '/'
            || $ruta[0] === '\\'
            || (strlen($ruta) >= 2 && ctype_alpha($ruta[0]) && $ruta[1] === ':');

        return $esAbsoluta ? $ruta : dirname(__DIR__).'/'.$ruta;
    }
}
