<?php

declare(strict_types=1);

/**
 * Pruebas unitarias de CertificadoLoader (carga por archivo y por Base64).
 *
 *   composer test    (o)    php tests/CertificadoLoaderTest.php
 */

use App\CertificadoLoader;
use App\Config;

require dirname(__DIR__).'/vendor/autoload.php';

$fallos = 0;
$ok = function (bool $cond, string $msg) use (&$fallos): void {
    echo ($cond ? '  [OK]  ' : '  [X]   ').$msg.PHP_EOL;
    if (! $cond) {
        $fallos++;
    }
};

$certPrueba = realpath(dirname(__DIR__).'/../botica-san-juan-backend/storage/app/sunat/certificado_prueba.p12');
if ($certPrueba === false || ! is_file($certPrueba)) {
    echo "  [X]   No se encontró certificado_prueba.p12 para las pruebas.".PHP_EOL;
    exit(1);
}

$clave = 'prueba-beta';
$p12Binario = (string) file_get_contents($certPrueba);
$tmpP12 = sys_get_temp_dir().'/test_cert_'.uniqid('', true).'.p12';
file_put_contents($tmpP12, $p12Binario);

try {
    echo "Pruebas de CertificadoLoader:".PHP_EOL;

    // 1. Carga por ruta de archivo (SUNAT_CERT_PATH)
    $pemArchivo = CertificadoLoader::pem($tmpP12, $clave);
    $ok(
        str_contains($pemArchivo, 'PRIVATE KEY') && str_contains($pemArchivo, 'CERTIFICATE'),
        'pem() carga .p12 desde archivo y devuelve PEM con clave y certificado'
    );

    // 2. Carga por Base64 (SUNAT_CERT_BASE64), incluso con saltos de línea
    $base64ConSaltos = chunk_split(base64_encode($p12Binario), 64, "\n");
    $pemBase64 = CertificadoLoader::pemDesdeBase64($base64ConSaltos, $clave);
    $ok(
        str_contains($pemBase64, 'PRIVATE KEY') && str_contains($pemBase64, 'CERTIFICATE'),
        'pemDesdeBase64() decodifica Base64 con saltos de línea y devuelve PEM válido'
    );

    // 3. cargarDesdeConfig() prioriza SUNAT_CERT_BASE64 sobre SUNAT_CERT_PATH
    putenv('SUNAT_CERT_CLAVE='.$clave);
    putenv('SUNAT_CERT_PATH=/ruta/inexistente/no_debe_usarse.p12');
    putenv('SUNAT_CERT_BASE64='.base64_encode($p12Binario));
    $configBase64 = Config::cargar('/ruta/inexistente/.env');
    $pemConfigB64 = CertificadoLoader::cargarDesdeConfig($configBase64);
    $ok(
        str_contains($pemConfigB64, 'PRIVATE KEY') && str_contains($pemConfigB64, 'CERTIFICATE'),
        'cargarDesdeConfig() prioriza SUNAT_CERT_BASE64 cuando está definido'
    );

    // 4. cargarDesdeConfig() usa SUNAT_CERT_PATH cuando SUNAT_CERT_BASE64 está vacío
    putenv('SUNAT_CERT_BASE64=');
    putenv('SUNAT_CERT_PATH='.$tmpP12);
    $configArchivo = Config::cargar('/ruta/inexistente/.env');
    $pemConfigArchivo = CertificadoLoader::cargarDesdeConfig($configArchivo);
    $ok(
        str_contains($pemConfigArchivo, 'PRIVATE KEY') && str_contains($pemConfigArchivo, 'CERTIFICATE'),
        'cargarDesdeConfig() recurre a SUNAT_CERT_PATH si SUNAT_CERT_BASE64 está vacío'
    );

    // 5. Base64 inválido lanza RuntimeException
    $lanzoInvalido = false;
    try {
        CertificadoLoader::pemDesdeBase64('%%%no-es-base64%%%', $clave);
    } catch (RuntimeException) {
        $lanzoInvalido = true;
    }
    $ok($lanzoInvalido, 'pemDesdeBase64() rechaza Base64 inválido con RuntimeException');

    // 6. Clave incorrecta lanza RuntimeException
    $lanzoClaveMala = false;
    try {
        CertificadoLoader::pemDesdeBase64(base64_encode($p12Binario), 'clave-erronea');
    } catch (RuntimeException) {
        $lanzoClaveMala = true;
    }
    $ok($lanzoClaveMala, 'pemDesdeBase64() rechaza clave incorrecta con RuntimeException');
} finally {
    @unlink($tmpP12);
    putenv('SUNAT_CERT_BASE64');
    putenv('SUNAT_CERT_PATH');
    putenv('SUNAT_CERT_CLAVE');
}

echo PHP_EOL;
if ($fallos === 0) {
    echo "RESULTADO: OK — 6/6 pruebas pasaron.".PHP_EOL;
    exit(0);
}

echo "RESULTADO: {$fallos} fallo(s).".PHP_EOL;
exit(1);
