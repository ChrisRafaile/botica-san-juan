<?php

declare(strict_types=1);

/**
 * Pruebas del receptor (Catálogo 06) y de los campos del XML firmado.
 *
 *   composer test    (o)    php tests/ReceptorYFirmadoTest.php
 *
 * La última prueba firma de verdad con el certificado de pruebas, sin enviar
 * nada a la SUNAT: comprueba en el XML firmado lo que la SUNAT va a leer.
 */

use App\Catalogo06;
use App\Config;
use App\EnvioSunat;
use App\FabricaComprobante;
use App\Firmado;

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

echo 'Catálogo 06'.PHP_EOL;
$ok(Catalogo06::normalizar('', '', '03') === '0', 'boleta sin documento -> 0 (clientes varios)');
$ok(Catalogo06::normalizar('1', '', '03') === '0', 'boleta con tipo DNI pero sin número -> 0');
$ok(Catalogo06::normalizar('', '45678912', '03') === '1', 'boleta con 8 dígitos -> 1 (DNI)');
$ok(Catalogo06::normalizar('', '20123456789', '03') === '6', 'boleta con 11 dígitos -> 6 (RUC)');
$ok(Catalogo06::normalizar('4', '001234567', '03') === '4', 'tipo explícito válido se respeta (CE)');
$ok(Catalogo06::normalizar('', 'X12', '03') === '0', 'número no reconocible sin tipo -> 0');
$ok(Catalogo06::normalizar('1', '45678912', '01') === '6', 'factura siempre -> 6');

echo PHP_EOL.'Firmado'.PHP_EOL;
$ok(Firmado::campos(null) === [] && Firmado::campos('') === [], 'sin XML no devuelve campos');
$campos = Firmado::campos('<xml>a</xml>');
$ok(base64_decode($campos['xml_firmado_base64'], true) === '<xml>a</xml>', 'base64 decodifica a los mismos bytes');
$ok($campos['xml_firmado_sha256'] === hash('sha256', '<xml>a</xml>'), 'sha256 sobre los bytes del XML');

echo PHP_EOL.'Factura sin RUC'.PHP_EOL;
$certPrueba = realpath(dirname(__DIR__).'/../botica-san-juan-backend/storage/app/sunat/certificado_prueba.p12');
$entorno = [
    'COMPANY_RUC' => '20000000001',
    'COMPANY_RAZON_SOCIAL' => 'BOTICA DE PRUEBA SAC',
    'COMPANY_DIRECCION' => 'AV. PRUEBA 123',
    'SUNAT_SOL_USUARIO' => 'MODDATOS',
    'SUNAT_SOL_CLAVE' => 'moddatos',
    'SUNAT_ENV' => 'beta',
    'SUNAT_CERT_PATH' => (string) $certPrueba,
    'SUNAT_CERT_CLAVE' => 'prueba-beta',
];
foreach ($entorno as $k => $v) {
    putenv("{$k}={$v}");
}

try {
    $config = Config::cargar(__DIR__.'/no-existe.env'); // aislado del .env local
    $fabrica = new FabricaComprobante($config);
    $base = [
        'tipo_comprobante' => 'boleta',
        'serie' => 'B001',
        'numero' => 99,
        'fecha_emision' => '2026-12-05 10:00:00',
        'lineas' => [
            ['codigo' => '1', 'descripcion' => 'GRAVADO', 'cantidad' => 1, 'valor_unitario' => 5.084746, 'afectacion' => '10'],
            ['codigo' => '2', 'descripcion' => 'EXONERADO', 'cantidad' => 10, 'valor_unitario' => 0.2, 'afectacion' => '20'],
        ],
    ];

    try {
        $fabrica->crear(['tipo_comprobante' => 'factura', 'serie' => 'F001'] + $base);
        $ok(false, 'factura sin RUC se rechaza con 422');
    } catch (InvalidArgumentException) {
        $ok(true, 'factura sin RUC se rechaza con 422');
    }

    $boleta = $fabrica->crear($base + ['cliente_documento' => null, 'cliente_tipo_doc' => '0']);
    $ok($boleta->getClient()->getTipoDoc() === '0', 'boleta sin documento: cliente tipo 0');

    echo PHP_EOL.'XML firmado (sin enviar)'.PHP_EOL;
    if ($certPrueba === false) {
        $ok(false, 'falta certificado_prueba.p12 para firmar');
    } else {
        $xml = (new EnvioSunat($config))->firmar($boleta);
        $ok(str_contains($xml, '<ds:Signature'), 'el XML lleva firma XMLDSig');
        $ok(preg_match('/<cac:AccountingCustomerParty>.*?schemeID="0".*?<\/cac:AccountingCustomerParty>/s', $xml) === 1,
            'el receptor se declara con schemeID="0"');
        $ok(str_contains($xml, '<cbc:TaxableAmount currencyID="PEN">5.08</cbc:TaxableAmount>')
            && str_contains($xml, '<cbc:TaxAmount currencyID="PEN">0.92</cbc:TaxAmount>')
            && str_contains($xml, '<cbc:TaxableAmount currencyID="PEN">2.00</cbc:TaxableAmount>'),
            'boleta mixta: gravada 5.08, IGV 0.92, exonerada 2.00');
        // Regresión B001-12: el IGV sobre la base redondeada daba 0.91 y un
        // total de 7.99 frente a los 8.00 cobrados.
        $ok(str_contains($xml, '<cbc:PayableAmount currencyID="PEN">8.00</cbc:PayableAmount>'),
            'el total declarado es lo cobrado: 8.00');
    }
} finally {
    foreach (array_keys($entorno) as $k) {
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
