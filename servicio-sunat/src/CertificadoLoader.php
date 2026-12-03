<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Carga el certificado del emisor y lo entrega como PEM, que es lo que Greenter
 * firma.
 * ---------------------------------------------------------------------------
 * Acepta un .p12/.pfx (lo que entrega una entidad certificadora) o un .pem ya
 * convertido, tanto desde archivo local (`SUNAT_CERT_PATH`) como desde Base64
 * en variable de entorno (`SUNAT_CERT_BASE64`, pensado para contenedores con
 * disco efímero como Render). El .p12 se abre con su clave y se vuelca a PEM
 * en memoria: la clave privada no se escribe nunca a disco en claro.
 */
final class CertificadoLoader
{
    /** Resuelve el certificado desde Config: prioriza SUNAT_CERT_BASE64 sobre SUNAT_CERT_PATH. */
    public static function cargarDesdeConfig(Config $config): string
    {
        $clave = $config->get('SUNAT_CERT_CLAVE', '') ?? '';
        $base64 = trim((string) ($config->get('SUNAT_CERT_BASE64', '') ?? ''));

        if ($base64 !== '') {
            return self::pemDesdeBase64($base64, $clave);
        }

        return self::pem($config->obligatorio('SUNAT_CERT_PATH'), $clave);
    }

    /** Devuelve el PEM (certificado + clave privada) leyendo un archivo .p12/.pfx o .pem. */
    public static function pem(string $ruta, string $clave): string
    {
        $ruta = self::resolver($ruta);

        if (! is_file($ruta)) {
            throw new RuntimeException("No se encontró el certificado en: {$ruta}");
        }

        $contenido = (string) file_get_contents($ruta);
        $ext = strtolower((string) pathinfo($ruta, PATHINFO_EXTENSION));

        return self::extraerPem($contenido, $clave, $ext === 'pem' ? 'pem' : null);
    }

    /** Devuelve el PEM (certificado + clave privada) decodificando SUNAT_CERT_BASE64 en memoria. */
    public static function pemDesdeBase64(string $base64, string $clave): string
    {
        $limpio = preg_replace('/\s+/', '', $base64) ?? '';
        $contenido = base64_decode($limpio, true);

        if ($contenido === false || $contenido === '') {
            throw new RuntimeException('SUNAT_CERT_BASE64 no contiene un Base64 válido.');
        }

        return self::extraerPem($contenido, $clave);
    }

    private static function extraerPem(string $contenido, string $clave, ?string $ext = null): string
    {
        $esPem = $ext === 'pem'
            || (str_contains($contenido, 'PRIVATE KEY') && str_contains($contenido, 'CERTIFICATE'));

        if ($esPem) {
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
