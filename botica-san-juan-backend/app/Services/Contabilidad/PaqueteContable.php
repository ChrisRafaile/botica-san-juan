<?php

namespace App\Services\Contabilidad;

use App\Models\ComprobanteElectronico;
use App\Services\NombreArchivoSunat;
use App\Services\Sunat\ConstanciaRecepcion;
use App\Services\Sunat\RespaldoComprobante;
use Carbon\CarbonInterface;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Paquete del mes para el contador: el registro de ventas en Excel, el XML
 * firmado y la constancia (CDR) de cada comprobante, en un solo ZIP.
 *
 * Solo se incluye lo que de verdad se envió y se recibió: si un comprobante
 * no conservó su XML firmado o todavía no tiene CDR, no se fabrica un sustituto
 * (no sería el documento declarado). Se anota en LEEME.txt para que el
 * contador sepa qué falta y por qué.
 */
class PaqueteContable
{
    public function __construct(
        private readonly RegistroVentasService $registro,
        private readonly RespaldoComprobante $respaldo,
        private readonly ConstanciaRecepcion $constancias,
        private readonly NombreArchivoSunat $nombres,
    ) {
    }

    /**
     * Arma el ZIP en un archivo temporal y devuelve su ruta.
     *
     * @return array{ruta: string, nombre: string, xml: int, cdr: int, faltantes: list<string>}
     */
    public function generar(CarbonInterface $desde, CarbonInterface $hasta, bool $incluirNotasVenta = false): array
    {
        $resultado = $this->registro->generar($desde, $hasta, $incluirNotasVenta);

        $ruta = tempnam(sys_get_temp_dir(), 'paquete');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el paquete contable.');
        }

        $zip->addFromString(RegistroVentasService::nombreArchivo($desde, $hasta, $incluirNotasVenta, 'xlsx'), $this->registro->aXlsx($resultado['filas'], 'Registro de ventas'));
        $zip->addFromString(RegistroVentasService::nombreArchivo($desde, $hasta, $incluirNotasVenta, 'csv'), $this->registro->aCsv($resultado['filas']));

        $xml = 0;
        $cdr = 0;
        $faltantes = [];
        /** @var ComprobanteElectronico $c */
        foreach ($resultado['comprobantes'] as $c) {
            $etiqueta = "{$c->serie}-{$c->numero}";
            try {
                $base = $this->nombres->base($c);
            } catch (Throwable) {
                $faltantes[] = "{$etiqueta}: tipo o serie no válidos para la SUNAT; no se adjuntan archivos.";

                continue;
            }

            $firmado = $this->respaldo->xmlFirmado($c);
            if ($firmado !== null) {
                $zip->addFromString("xml/{$base}.xml", $firmado);
                $xml++;
            } elseif ($c->estado_sunat !== 'pendiente') {
                $faltantes[] = "{$etiqueta}: el XML firmado no se conservó.";
            }

            $constancia = $this->constancias->contenido($c);
            if ($constancia !== null) {
                $zip->addFromString('cdr/'.$this->constancias->nombreDescarga($c), $constancia);
                $cdr++;
            } else {
                $faltantes[] = "{$etiqueta}: sin constancia de recepción (estado {$c->estado_sunat}).";
            }
        }

        $resumen = $resultado['resumen'];
        $leeme = "Paquete contable · Botica San Juan\r\n"
            ."Periodo: {$desde->format('d/m/Y')} al {$hasta->format('d/m/Y')}\r\n"
            .'Generado: '.now()->format('d/m/Y H:i')."\r\n\r\n"
            ."Comprobantes en el registro: {$resumen['comprobantes']}\r\n"
            .sprintf("Base gravada: %.2f · Exonerado: %.2f · Inafecto: %.2f · IGV: %.2f · Total: %.2f\r\n",
                $resumen['base_gravada'], $resumen['exonerado'], $resumen['inafecto'], $resumen['igv'], $resumen['total'])
            ."XML firmados: {$xml} · Constancias CDR: {$cdr}\r\n";
        if ($resultado['avisos'] !== []) {
            $leeme .= "\r\nAvisos:\r\n- ".implode("\r\n- ", $resultado['avisos'])."\r\n";
        }
        if ($faltantes !== []) {
            $leeme .= "\r\nArchivos que no se incluyen:\r\n- ".implode("\r\n- ", $faltantes)."\r\n";
        }
        $zip->addFromString('LEEME.txt', "\u{FEFF}".$leeme);
        $zip->close();

        return [
            'ruta' => $ruta,
            'nombre' => 'Paquete_Contable_'.RegistroVentasService::etiquetaPeriodo($desde, $hasta).'.zip',
            'xml' => $xml,
            'cdr' => $cdr,
            'faltantes' => $faltantes,
        ];
    }
}
