<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * El extractor deduce la afectación de cada producto a partir de los XML
 * firmados: elige por frecuencia, lee XML sueltos y dentro de ZIP, ancla por
 * descripción cuando no hay código, y NO esconde los conflictos.
 */
class ExtraerExoneradosSunatTest extends TestCase
{
    private string $carpeta;
    private string $salida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = storage_path('framework/testing/envio-'.uniqid());
        File::ensureDirectoryExists($this->carpeta);
        $this->salida = $this->carpeta.'/afectacion.csv';
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_deduce_afectacion_por_frecuencia_marca_conflictos_y_lee_zip(): void
    {
        // Factura 1: 001 exonerado (20), 002 gravado (10).
        File::put($this->carpeta.'/f1.xml', $this->invoice([
            ['001', 'PARACETAMOL 500MG', '20'],
            ['002', 'ALCOHOL 70% 1L', '10'],
        ]));

        // Factura 2: 001 exonerado de nuevo (con descripción más larga),
        // y una línea SIN código que hay que anclar por su descripción.
        File::put($this->carpeta.'/f2.xml', $this->invoice([
            ['001', 'PARACETAMOL 500 MG TABLETAS', '20'],
            ['',    'GUANTES DE LATEX TALLA M',    '30'],
        ]));

        // Factura 3 DENTRO DE UN ZIP: 001 gravado (10) -> genera conflicto;
        // 002 gravado otra vez.
        $this->zip($this->carpeta.'/f3.zip', 'f3.xml', $this->invoice([
            ['001', 'PARACETAMOL 500MG', '10'],
            ['002', 'ALCOHOL 70% 1L',    '10'],
        ]));

        $this->artisan('sunat:extraer-exonerados', [
            'carpeta' => $this->carpeta,
            '--salida' => $this->salida,
        ])->assertSuccessful();

        $filas = $this->leerCsv($this->salida);

        // 001: visto 20 dos veces y 10 una -> domina 20, con conflicto, 3 veces,
        // y conserva la descripción más larga.
        $p001 = $filas['001'];
        $this->assertSame('20', $p001['afectacion']);
        $this->assertSame('Exonerado', $p001['nombre_afectacion']);
        $this->assertSame('no', $p001['afecto_igv']);
        $this->assertSame('si', $p001['conflicto']);
        $this->assertSame('3', $p001['veces']);
        $this->assertStringContainsString('TABLETAS', $p001['descripcion']);

        // 002: siempre gravado, sin conflicto.
        $p002 = $filas['002'];
        $this->assertSame('10', $p002['afectacion']);
        $this->assertSame('si', $p002['afecto_igv']);
        $this->assertSame('no', $p002['conflicto']);
        $this->assertSame('2', $p002['veces']);

        // La línea sin código se ancla por descripción y queda inafecta.
        $guantes = $this->filaPorDescripcion($filas, 'GUANTES');
        $this->assertNotNull($guantes);
        $this->assertSame('', $guantes['codigo']);
        $this->assertSame('30', $guantes['afectacion']);
        $this->assertSame('Inafecto', $guantes['nombre_afectacion']);
    }

    public function test_min_excluye_productos_poco_frecuentes(): void
    {
        File::put($this->carpeta.'/f1.xml', $this->invoice([
            ['001', 'PARACETAMOL 500MG', '20'],
            ['002', 'ALCOHOL 70% 1L', '10'],
        ]));
        File::put($this->carpeta.'/f2.xml', $this->invoice([
            ['001', 'PARACETAMOL 500MG', '20'],
        ]));

        $this->artisan('sunat:extraer-exonerados', [
            'carpeta' => $this->carpeta,
            '--salida' => $this->salida,
            '--min' => 2,
        ])->assertSuccessful();

        $filas = $this->leerCsv($this->salida);

        $this->assertArrayHasKey('001', $filas);   // visto 2 veces, entra
        $this->assertArrayNotHasKey('002', $filas); // visto 1 vez, se excluye
    }

    public function test_carpeta_inexistente_falla_sin_reventar(): void
    {
        $this->artisan('sunat:extraer-exonerados', [
            'carpeta' => $this->carpeta.'/no-existe',
        ])->assertFailed();
    }

    /**
     * Construye un Invoice UBL 2.1 mínimo pero realista, con prefijos de
     * espacio de nombres estándar.
     *
     * @param  list<array{0:string,1:string,2:string}>  $lineas  [codigo, descripcion, tipAfeIgv]
     */
    private function invoice(array $lineas): string
    {
        $cuerpo = '';
        foreach ($lineas as $i => [$codigo, $descripcion, $afect]) {
            $n = $i + 1;
            $idItem = $codigo !== ''
                ? "<cac:SellersItemIdentification><cbc:ID>{$codigo}</cbc:ID></cac:SellersItemIdentification>"
                : '';
            $scheme = $afect === '10' ? '1000' : ($afect === '20' ? '9997' : '9998');

            $cuerpo .= <<<XML
                <cac:InvoiceLine>
                  <cbc:ID>{$n}</cbc:ID>
                  <cbc:InvoicedQuantity unitCode="NIU">1</cbc:InvoicedQuantity>
                  <cac:TaxTotal>
                    <cac:TaxSubtotal>
                      <cac:TaxCategory>
                        <cbc:TaxExemptionReasonCode>{$afect}</cbc:TaxExemptionReasonCode>
                        <cac:TaxScheme><cbc:ID>{$scheme}</cbc:ID></cac:TaxScheme>
                      </cac:TaxCategory>
                    </cac:TaxSubtotal>
                  </cac:TaxTotal>
                  <cac:Item>
                    <cbc:Description>{$descripcion}</cbc:Description>
                    {$idItem}
                  </cac:Item>
                </cac:InvoiceLine>

            XML;
        }

        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
                 xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
                 xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
          <cbc:ID>F001-1</cbc:ID>
          <cbc:InvoiceTypeCode>01</cbc:InvoiceTypeCode>
        {$cuerpo}</Invoice>
        XML;
    }

    private function zip(string $ruta, string $nombreInterno, string $contenido): void
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($ruta, ZipArchive::CREATE) === true);
        $zip->addFromString($nombreInterno, $contenido);
        $zip->close();
    }

    /**
     * Lee el CSV de salida indexado por código (las filas sin código quedan
     * accesibles por descripción con filaPorDescripcion).
     *
     * @return array<string, array<string,string>>
     */
    private function leerCsv(string $ruta): array
    {
        $this->assertFileExists($ruta);
        $texto = file_get_contents($ruta);
        // Quita el BOM.
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);
        $lineas = array_filter(explode("\n", trim($texto)));
        $cabecera = str_getcsv(array_shift($lineas), ';');

        $filas = [];
        foreach ($lineas as $i => $linea) {
            $valores = str_getcsv($linea, ';');
            $fila = array_combine($cabecera, $valores);
            $clave = $fila['codigo'] !== '' ? $fila['codigo'] : 'DESC_'.$i;
            $filas[$clave] = $fila;
        }

        return $filas;
    }

    /**
     * @param  array<string, array<string,string>>  $filas
     * @return array<string,string>|null
     */
    private function filaPorDescripcion(array $filas, string $fragmento): ?array
    {
        foreach ($filas as $fila) {
            if (str_contains($fila['descripcion'], $fragmento)) {
                return $fila;
            }
        }

        return null;
    }
}
