<?php

declare(strict_types=1);

/**
 * IssueDate/IssueTime en hora de Lima.
 *
 *   composer test    (o)    php tests/ZonaHorariaTest.php
 *
 * El contenedor de Render corre en UTC. Una fecha con desfase (+00:00, Z) se
 * convierte a Lima y una sin desfase se toma como hora de Lima: en ambos casos
 * el XML declara la hora local de la botica.
 */

use App\Config;
use App\EnvioSunat;
use App\FabricaComprobante;

require dirname(__DIR__).'/vendor/autoload.php';

// Como en el contenedor: PHP en UTC y sin APP_TIMEZONE.
date_default_timezone_set('UTC');
putenv('APP_TIMEZONE');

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

$horaDelXml = function (string $fecha) use ($config, $emisorReal): array {
    $cfg = $config();
    $boleta = (new FabricaComprobante($cfg))->crear([
        'emisor' => $emisorReal,
        'tipo_comprobante' => 'boleta',
        'serie' => 'B001',
        'numero' => 9,
        'fecha_emision' => $fecha,
        'lineas' => [
            ['codigo' => '1', 'descripcion' => 'PARACETAMOL', 'cantidad' => 1, 'valor_unitario' => 5.084746, 'afectacion' => '10'],
        ],
    ]);
    $xml = (new EnvioSunat($cfg))->firmar($boleta);
    preg_match('#<cbc:IssueDate>([^<]+)</cbc:IssueDate>#', $xml, $d);
    preg_match('#<cbc:IssueTime>([^<]+)</cbc:IssueTime>#', $xml, $t);

    return [$d[1] ?? '', $t[1] ?? ''];
};

try {
    if ($certPrueba === false) {
        $ok(false, 'falta certificado_prueba.p12 para firmar');
    } else {
        [$dia, $hora] = $horaDelXml('2026-12-07T23:44:00+00:00');
        $ok($dia === '2026-12-07' && $hora === '18:44:00', "23:44 UTC se declara como 2026-12-07 18:44:00 de Lima (salió {$dia} {$hora})");

        [$dia, $hora] = $horaDelXml('2026-12-07T18:44:00-05:00');
        $ok($dia === '2026-12-07' && $hora === '18:44:00', "18:44-05:00 queda igual (salió {$dia} {$hora})");

        [$dia, $hora] = $horaDelXml('2026-12-07 18:44:00');
        $ok($dia === '2026-12-07' && $hora === '18:44:00', "sin desfase se toma como hora de Lima (salió {$dia} {$hora})");

        [$dia, $hora] = $horaDelXml('2026-12-08T02:10:00Z');
        $ok($dia === '2026-12-07' && $hora === '21:10:00', "02:10 UTC del 8 sigue siendo el día 7 en Lima (salió {$dia} {$hora})");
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
