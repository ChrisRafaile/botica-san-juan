<?php

declare(strict_types=1);

/**
 * Pruebas del emisor: qué RUC se firma y cuándo no se firma.
 *
 *   composer test    (o)    php tests/EmisorTest.php
 *
 * El RUC real de la botica es de persona natural (prefijo 10). Se comprueba
 * que se acepta, que el XML firmado lo lleva y que en producción no se firma
 * con un RUC distinto del que tiene el usuario SOL.
 */

use App\Config;
use App\Emisor;
use App\EmisorIncoherente;
use App\EnvioSunat;
use App\FabricaComprobante;

require dirname(__DIR__).'/vendor/autoload.php';

$fallos = 0;
$total = 0;
$ok = function (bool $cond, string $msg) use (&$fallos, &$total): void {
    $total++;
    echo ($cond ? '  [OK]  ' : '  [X]   ').$msg.PHP_EOL;
    if (! $cond) {
        $fallos++;
    }
};

$certPrueba = realpath(dirname(__DIR__).'/../botica-san-juan-backend/storage/app/sunat/certificado_prueba.p12');
$entornoBase = [
    'COMPANY_RUC' => '20000000001',
    'COMPANY_RAZON_SOCIAL' => 'BOTICA DEL ENTORNO SAC',
    'COMPANY_DIRECCION' => 'AV. ENTORNO 123',
    'SUNAT_SOL_USUARIO' => 'MODDATOS',
    'SUNAT_SOL_CLAVE' => 'moddatos',
    'SUNAT_ENV' => 'beta',
    'SUNAT_CERT_PATH' => (string) $certPrueba,
    'SUNAT_CERT_CLAVE' => 'prueba-beta',
];

/** Config aislada del .env local con el entorno dado. */
$config = function (array $cambios = []) use ($entornoBase): Config {
    foreach ($cambios + $entornoBase as $k => $v) {
        putenv("{$k}={$v}");
    }

    return Config::cargar(__DIR__.'/no-existe.env');
};

$emisorReal = [
    'ruc' => '10075148297',
    'razon_social' => 'RAFAILE ORUE RUTHERFORD LINCOLN',
    'nombre_comercial' => 'BOTICAS SAN JUAN',
    'direccion' => 'AV. SAN JUAN 100',
];

try {
    echo 'Origen del RUC'.PHP_EOL;
    $empresa = Emisor::resolver($config(), ['emisor' => $emisorReal]);
    $ok($empresa->getRuc() === '10075148297', 'beta: el RUC de persona natural (10) del payload se firma');
    $ok($empresa->getRazonSocial() === 'RAFAILE ORUE RUTHERFORD LINCOLN', 'la razón social sale del payload');
    $ok($empresa->getAddress()->getDireccion() === 'AV. SAN JUAN 100', 'la dirección sale del payload');

    $empresa = Emisor::resolver($config(), []);
    $ok($empresa->getRuc() === '20000000001', 'sin `emisor` en el payload se usa COMPANY_RUC (backend antiguo)');
    $ok($empresa->getRazonSocial() === 'BOTICA DEL ENTORNO SAC', 'y la razón social del entorno');

    $empresa = Emisor::resolver($config(), ['emisor' => ['ruc' => '10075148297', 'direccion' => '']]);
    $ok($empresa->getAddress()->getDireccion() === 'AV. ENTORNO 123', 'campo vacío en el payload cae al entorno');

    echo PHP_EOL.'Validación'.PHP_EOL;
    $ok(Emisor::rucValido('10075148297') && Emisor::rucValido('20000000001'), 'prefijos 10 y 20 válidos');
    $ok(! Emisor::rucValido('30075148297') && ! Emisor::rucValido('1007514829'), 'prefijo 30 o 10 dígitos: inválido');
    try {
        Emisor::resolver($config(), ['emisor' => ['ruc' => '30075148297']]);
        $ok(false, 'un RUC mal formado se rechaza con 422');
    } catch (InvalidArgumentException) {
        $ok(true, 'un RUC mal formado se rechaza con 422');
    }

    echo PHP_EOL.'Producción: el RUC tiene que ser el del usuario SOL'.PHP_EOL;
    try {
        Emisor::resolver($config(['SUNAT_ENV' => 'produccion']), ['emisor' => $emisorReal]);
        $ok(false, 'RUC distinto de COMPANY_RUC: no se firma');
    } catch (EmisorIncoherente $e) {
        $ok(! ($e instanceof InvalidArgumentException), 'RUC distinto de COMPANY_RUC: no se firma (500 pendiente, no 422)');
        $ok(str_contains($e->getMessage(), 'COMPANY_RUC'), 'el mensaje dice qué variable actualizar');
    }
    $empresa = Emisor::resolver($config(['SUNAT_ENV' => 'produccion', 'COMPANY_RUC' => '10075148297']), ['emisor' => $emisorReal]);
    $ok($empresa->getRuc() === '10075148297', 'con COMPANY_RUC actualizado, producción firma con el RUC real');

    echo PHP_EOL.'XML firmado (sin enviar)'.PHP_EOL;
    if ($certPrueba === false) {
        $ok(false, 'falta certificado_prueba.p12 para firmar');
    } else {
        $cfg = $config();
        $boleta = (new FabricaComprobante($cfg))->crear([
            'emisor' => $emisorReal,
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'numero' => 7,
            'fecha_emision' => '2026-12-05 10:00:00',
            'lineas' => [
                ['codigo' => '1', 'descripcion' => 'PARACETAMOL', 'cantidad' => 1, 'valor_unitario' => 5.084746, 'afectacion' => '10'],
            ],
        ]);
        $xml = (new EnvioSunat($cfg))->firmar($boleta);
        $ok(str_contains($xml, '10075148297'), 'el XML firmado declara el RUC 10075148297');
        $ok(! str_contains($xml, '20000000001'), 'y no el COMPANY_RUC del entorno');
        $ok(str_contains($xml, 'RAFAILE ORUE RUTHERFORD LINCOLN'), 'con la razón social real');
    }
} finally {
    foreach (array_keys($entornoBase) as $k) {
        putenv($k);
    }
}

echo PHP_EOL;
if ($fallos === 0) {
    echo "RESULTADO: OK — {$total}/{$total} pruebas pasaron.".PHP_EOL;
    exit(0);
}

echo "RESULTADO: {$fallos} fallo(s) de {$total}.".PHP_EOL;
exit(1);
