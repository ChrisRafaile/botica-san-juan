<?php

namespace App\Services\Contabilidad;

use RuntimeException;
use ZipArchive;

/**
 * Escribe un .xlsx de una sola hoja (Office Open XML) con ZipArchive.
 *
 * El registro de ventas es una tabla plana: cabecera en negrita, texto e
 * importes con dos decimales. Para eso no hace falta una librería de hojas de
 * cálculo; basta con el paquete mínimo que Excel, LibreOffice y Google Sheets
 * abren. Los textos van como cadenas en línea, así que un DNI o un RUC con
 * ceros a la izquierda no se convierte en número.
 */
class HojaXlsx
{
    /**
     * @param  list<list<string|int|float|null>>  $filas  la primera es la cabecera
     * @return string contenido binario del .xlsx
     */
    public function generar(string $titulo, array $filas): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo .xlsx.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$this->texto(mb_substr($this->nombreHoja($titulo), 0, 31)).'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        /* Estilos: 0 normal, 1 cabecera en negrita, 2 importe con dos decimales. */
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            .'</styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->hoja($filas));
        $zip->close();

        $contenido = (string) file_get_contents($ruta);
        @unlink($ruta);

        return $contenido;
    }

    /** @param  list<list<string|int|float|null>>  $filas */
    private function hoja(array $filas): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetData>';
        foreach ($filas as $i => $fila) {
            $n = $i + 1;
            $xml .= '<row r="'.$n.'">';
            foreach (array_values($fila) as $j => $valor) {
                $ref = $this->columna($j).$n;
                if ($i === 0) {
                    $xml .= '<c r="'.$ref.'" t="inlineStr" s="1"><is><t>'.$this->texto((string) $valor).'</t></is></c>';
                } elseif (is_int($valor) || is_float($valor)) {
                    $xml .= '<c r="'.$ref.'" s="2"><v>'.$valor.'</v></c>';
                } elseif ($valor !== null && $valor !== '') {
                    $xml .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.$this->texto((string) $valor).'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }

    private function columna(int $indice): string
    {
        $letras = '';
        for ($i = $indice; $i >= 0; $i = intdiv($i, 26) - 1) {
            $letras = chr(65 + $i % 26).$letras;
        }

        return $letras;
    }

    private function texto(string $valor): string
    {
        /* Quita los caracteres de control que el XML no admite. */
        $valor = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $valor);

        return htmlspecialchars($valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function nombreHoja(string $titulo): string
    {
        $nombre = trim((string) preg_replace('/[\[\]\*\?\/\\\\:]/', ' ', $titulo));

        return $nombre !== '' ? $nombre : 'Hoja1';
    }
}
