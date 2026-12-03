<?php

declare(strict_types=1);

/**
 * Verificación OFFLINE del núcleo: cargar el certificado de prueba, construir un
 * comprobante UBL con una línea gravada y otra exonerada, firmarlo, y comprobar
 * que el XML firmado sale bien. NO toca la red: aísla lo difícil (UBL + firma)
 * de lo que depende de la SUNAT (el envío).
 *
 *   composer smoke     (o)     php bin/smoke.php
 */

use App\Config;
use App\EnvioSunat;
use App\FabricaComprobante;
use App\MontoEnLetras;

require dirname(__DIR__).'/vendor/autoload.php';

$fallos = 0;
$ok = function (bool $cond, string $msg) use (&$fallos): void {
    echo ($cond ? '  [OK]  ' : '  [X]   ').$msg.PHP_EOL;
    if (! $cond) {
        $fallos++;
    }
};

/* --- 1) Leyenda en letras (unitario, sin dependencias) --- */
echo "Monto en letras:".PHP_EOL;
$ok(MontoEnLetras::convertir(198.00) === 'SON CIENTO NOVENTA Y OCHO CON 00/100 SOLES', '198.00 -> '.MontoEnLetras::convertir(198.00));
$ok(MontoEnLetras::convertir(1.50) === 'SON UNO CON 50/100 SOLES', '1.50 -> '.MontoEnLetras::convertir(1.50));
$ok(MontoEnLetras::convertir(100.00) === 'SON CIEN CON 00/100 SOLES', '100.00 -> '.MontoEnLetras::convertir(100.00));
$ok(MontoEnLetras::convertir(2021.05) === 'SON DOS MIL VEINTIUNO CON 05/100 SOLES', '2021.05 -> '.MontoEnLetras::convertir(2021.05));
$ok(MontoEnLetras::convertir(1_000_000.00) === 'SON UN MILLON CON 00/100 SOLES', '1000000 -> '.MontoEnLetras::convertir(1_000_000.00));

/* --- 2) Construcción + firma con el certificado de PRUEBA --- */
$cert = realpath(dirname(__DIR__).'/../botica-san-juan-backend/storage/app/sunat/certificado_prueba.p12');

if ($cert === false) {
    echo PHP_EOL."  [X]   No se encontró el certificado de prueba. Genera primero certificado_prueba.p12.".PHP_EOL;
    exit(1);
}

// Entorno de prueba: RUC/credenciales de homologación de la SUNAT.
putenv('SUNAT_ENV=beta');
putenv('SUNAT_CERT_PATH='.$cert);
putenv('SUNAT_CERT_CLAVE=prueba-beta');
putenv('COMPANY_RUC=20000000001');
putenv('COMPANY_RAZON_SOCIAL=BOTICA SAN JUAN SAC');
putenv('COMPANY_NOMBRE_COMERCIAL=Botica San Juan');
putenv('COMPANY_DIRECCION=AV. PRINCIPAL 123');
putenv('SUNAT_SOL_USUARIO=MODDATOS');
putenv('SUNAT_SOL_CLAVE=moddatos');

$config = Config::cargar('/ruta/que/no/existe'); // fuerza lectura desde putenv

$payload = [
    'tipo_comprobante' => 'boleta',
    'serie' => 'B001',
    'numero' => 123,
    'fecha_emision' => '2026-12-02T10:30:00',
    'moneda' => 'PEN',
    'cliente' => ['tipo_doc' => '1', 'num_doc' => '44556677', 'nombre' => 'JUAN PEREZ'],
    'lineas' => [
        ['codigo' => '001', 'descripcion' => 'PARACETAMOL 500MG', 'cantidad' => 2, 'valor_unitario' => 50.0, 'afectacion' => '10'],
        ['codigo' => '002', 'descripcion' => 'INSULINA NPH',       'cantidad' => 1, 'valor_unitario' => 80.0, 'afectacion' => '20'],
    ],
];

echo PHP_EOL."Construcción + firma UBL:".PHP_EOL;

try {
    $invoice = (new FabricaComprobante($config))->crear($payload);
    $xml = (new EnvioSunat($config))->firmar($invoice);

    $ok($xml !== '', 'Greenter devolvió XML firmado ('.strlen($xml).' bytes)');
    $ok(str_contains($xml, 'Signature'), 'El XML lleva firma digital (ds:Signature)');
    $ok(str_contains($xml, 'B001'), 'Serie B001 presente');
    $ok(str_contains($xml, '<cbc:TaxExemptionReasonCode>10</cbc:TaxExemptionReasonCode>'), 'Línea gravada (afectación 10)');
    $ok(str_contains($xml, '<cbc:TaxExemptionReasonCode>20</cbc:TaxExemptionReasonCode>'), 'Línea exonerada (afectación 20)');
    $ok(str_contains($xml, 'CIENTO NOVENTA Y OCHO CON 00/100 SOLES'), 'Leyenda del total (198.00) correcta');
    // Totales: gravadas 100, IGV 18, importe 198.
    $ok(preg_match('/>18\.00</', $xml) === 1, 'IGV 18.00 declarado');
    $ok(preg_match('/>198\.00</', $xml) === 1, 'Importe total 198.00 declarado');

    // Deja el XML firmado a la vista para inspección manual.
    $destino = dirname(__DIR__).'/storage/smoke-firmado.xml';
    @mkdir(dirname($destino), 0775, true);
    file_put_contents($destino, $xml);
    echo "  XML firmado guardado en: {$destino}".PHP_EOL;
} catch (\Throwable $e) {
    $ok(false, 'Excepción: '.$e->getMessage());
}

echo PHP_EOL;
if ($fallos === 0) {
    echo "RESULTADO: OK — núcleo UBL+firma verificado offline.".PHP_EOL;
    exit(0);
}

echo "RESULTADO: {$fallos} fallo(s).".PHP_EOL;
exit(1);
