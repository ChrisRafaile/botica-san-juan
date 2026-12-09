<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Pedido;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DatosFiscalesDesdeConfiguracion;
use Tests\TestCase;
use ZipArchive;

/**
 * Registro de ventas del contador leído de `comprobantes_electronicos`, su
 * exportación a CSV y Excel, y el paquete ZIP del mes con XML y CDR.
 */
class RegistroVentasTest extends TestCase
{
    use DatosFiscalesDesdeConfiguracion;
    use RefreshDatabase;

    private ?Usuario $cliente = null;

    private ?string $token = null;

    private const XML_FACTURA = '<?xml version="1.0" encoding="UTF-8"?><Invoice><cbc:ID>F001-5</cbc:ID></Invoice>';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['company.ruc' => '20000000001']);
        $this->usarDatosFiscalesDeConfiguracion();
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));
    }

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('prueba')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function pedido(array $datos): Pedido
    {
        $this->cliente ??= $this->crearCliente();

        return Pedido::create($datos + [
            'usuario_id' => $this->cliente->id,
            'fecha_pedido' => now(),
            'fecha' => now(),
            'estado' => 'completado',
            'cliente_tipo_documento' => 'sin_documento',
        ]);
    }

    private function comprobante(array $datos, ?Pedido $pedido = null): ComprobanteElectronico
    {
        return ComprobanteElectronico::create($datos + [
            'pedido_id' => $pedido?->id,
            'cliente_nombre' => 'CLIENTE',
            'cliente_documento' => null,
            'estado_sunat' => 'pendiente',
            'fecha_emision' => '2026-11-15 10:00:00',
        ]);
    }

    private function sembrarNoviembre(): void
    {
        $factura = $this->pedido(['total' => 118.00, 'subtotal_gravado' => 100.00, 'igv' => 18.00,
            'cliente_tipo_documento' => 'ruc', 'cliente_documento' => '20123456789']);
        $this->comprobante(['tipo_comprobante' => 'factura', 'serie' => 'F001', 'numero' => 5, 'total' => 118.00,
            'cliente_nombre' => 'DROGUERIA SAC', 'cliente_documento' => '20123456789', 'estado_sunat' => 'aceptada',
            'fecha_emision' => '2026-11-03 09:00:00', 'xml_firmado' => self::XML_FACTURA,
            'xml_firmado_sha256' => hash('sha256', self::XML_FACTURA),
            'cdr_zip_base64' => base64_encode('PK-cdr-F001-5')], $factura);

        $boleta = $this->pedido(['total' => 20.00, 'subtotal_gravado' => 8.47, 'subtotal_exonerado' => 10.00, 'igv' => 1.53,
            'cliente_tipo_documento' => 'dni', 'cliente_documento' => '45678912']);
        $this->comprobante(['tipo_comprobante' => 'boleta', 'serie' => 'B001', 'numero' => 12, 'total' => 20.00,
            'cliente_nombre' => 'ANA PEREZ', 'cliente_documento' => '45678912', 'fecha_emision' => '2026-11-10 18:30:00'], $boleta);

        $anulada = $this->pedido(['total' => 5.00, 'subtotal_gravado' => 4.24, 'igv' => 0.76]);
        $this->comprobante(['tipo_comprobante' => 'boleta', 'serie' => 'B001', 'numero' => 13, 'total' => 5.00,
            'estado_sunat' => 'anulada', 'fecha_emision' => '2026-11-25 08:00:00'], $anulada);

        /* Fuera del periodo. */
        $this->comprobante(['tipo_comprobante' => 'boleta', 'serie' => 'B001', 'numero' => 30, 'total' => 9.00,
            'fecha_emision' => '2026-12-02 08:00:00'], $this->pedido(['total' => 9.00, 'subtotal_gravado' => 7.63, 'igv' => 1.37]));

        /* Venta de mostrador sin comprobante electrónico. */
        $this->pedido(['origen' => 'pos', 'fecha' => '2026-11-18 16:00:00', 'total' => 3.50, 'subtotal_exonerado' => 3.50]);
    }

    public function test_el_registro_lee_los_comprobantes_con_las_columnas_sunat(): void
    {
        $this->sembrarNoviembre();

        $r = $this->comoAdmin()->getJson('/api/reportes/registro-ventas?mes=2026-11')->assertOk();

        $r->assertJsonPath('periodo.desde', '2026-11-01')
            ->assertJsonPath('periodo.hasta', '2026-11-30')
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0', [
                'fecha_emision' => '03/11/2026', 'tipo_comprobante' => '01', 'serie' => 'F001', 'numero' => 5,
                'tipo_documento_cliente' => 'RUC', 'numero_documento_cliente' => '20123456789', 'cliente' => 'DROGUERIA SAC',
                'base_gravada' => 100, 'exonerado' => 0, 'inafecto' => 0, 'igv' => 18, 'total' => 118, 'estado_sunat' => 'aceptado',
            ])
            ->assertJsonPath('data.1.tipo_comprobante', '03')
            ->assertJsonPath('data.1.tipo_documento_cliente', 'DNI')
            ->assertJsonPath('data.1.exonerado', 10)
            ->assertJsonPath('data.1.estado_sunat', 'pendiente')
            ->assertJsonPath('data.2.numero', 13)
            ->assertJsonPath('data.2.total', 0)
            ->assertJsonPath('data.2.estado_sunat', 'anulado')
            ->assertJsonPath('data.2.tipo_documento_cliente', '-')
            ->assertJsonPath('resumen.total', 138)
            ->assertJsonPath('resumen.igv', 19.53);

        $this->assertStringContainsString('1 comprobantes siguen pendientes', implode(' ', $r->json('avisos')));
    }

    public function test_las_notas_de_venta_solo_entran_si_se_piden(): void
    {
        $this->sembrarNoviembre();

        $this->comoAdmin()->getJson('/api/reportes/registro-ventas?mes=2026-11&incluir_notas_venta=1')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.2.tipo_comprobante', 'NV')
            ->assertJsonPath('data.2.exonerado', 3.5)
            ->assertJsonPath('data.2.estado_sunat', '-');
    }

    public function test_csv_con_cabecera_y_sin_perder_ceros_del_documento(): void
    {
        $this->sembrarNoviembre();

        $r = $this->comoAdmin()->get('/api/reportes/registro-ventas/csv?desde=2026-11-01&hasta=2026-11-30')->assertOk();

        $csv = $r->streamedContent();
        $lineas = explode("\r\n", trim($csv));
        $this->assertSame("\u{FEFF}Fecha emisión;Tipo comprobante;Serie;Número;Tipo doc. cliente;N° doc. cliente;Razón social / Nombre;Base imponible gravada;Exonerado;Inafecto;IGV;Total;Estado SUNAT", $lineas[0]);
        $this->assertSame('03/11/2026;01;F001;5;RUC;20123456789;DROGUERIA SAC;100.00;0.00;0.00;18.00;118.00;aceptado', $lineas[1]);
        $this->assertCount(4, $lineas);
        $this->assertStringContainsString('Registro_Ventas_2026-11.csv', $r->headers->get('Content-Disposition'));
    }

    public function test_excel_es_un_xlsx_valido_con_las_filas_y_el_total(): void
    {
        $this->sembrarNoviembre();

        $r = $this->comoAdmin()->get('/api/reportes/registro-ventas/xlsx?mes=2026-11')->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $r->headers->get('Content-Type'));

        $hoja = $this->leerZip($r->streamedContent())['xl/worksheets/sheet1.xml'];
        $xml = simplexml_load_string($hoja);
        $this->assertNotFalse($xml);
        $this->assertCount(5, $xml->sheetData->row, 'cabecera + 3 comprobantes + total');
        $this->assertStringContainsString('<t>Estado SUNAT</t>', $hoja);
        $this->assertStringContainsString('<t xml:space="preserve">20123456789</t>', $hoja, 'el RUC va como texto');
        $this->assertStringContainsString('<c r="L5" s="2"><v>138</v></c>', $hoja);
    }

    public function test_el_paquete_zip_trae_excel_xml_firmados_y_cdr_del_periodo(): void
    {
        $this->sembrarNoviembre();

        $r = $this->comoAdmin()->get('/api/reportes/registro-ventas/paquete?mes=2026-11')->assertOk();
        $this->assertSame('1', $r->headers->get('X-Paquete-Xml'));
        $this->assertSame('1', $r->headers->get('X-Paquete-Cdr'));

        $archivos = $this->leerZip((string) file_get_contents($r->getFile()->getPathname()));
        $this->assertArrayHasKey('Registro_Ventas_2026-11.xlsx', $archivos);
        $this->assertArrayHasKey('Registro_Ventas_2026-11.csv', $archivos);
        $this->assertSame(self::XML_FACTURA, $archivos['xml/20000000001-01-F001-00000005.xml']);
        $this->assertSame('PK-cdr-F001-5', $archivos['cdr/R-20000000001-01-F001-00000005.zip']);
        $this->assertStringContainsString('B001-12: sin constancia de recepción (estado pendiente)', $archivos['LEEME.txt']);
        $this->assertStringContainsString('B001-13: el XML firmado no se conservó', $archivos['LEEME.txt']);
        $this->assertCount(5, $archivos);
    }

    public function test_los_nombres_llevan_el_periodo_y_separan_el_oficial_del_interno(): void
    {
        $this->sembrarNoviembre();

        $oficial = $this->comoAdmin()->get('/api/reportes/registro-ventas/xlsx?mes=2026-11')->assertOk();
        $this->assertStringContainsString('Registro_Ventas_2026-11.xlsx', $oficial->headers->get('Content-Disposition'));

        $interno = $this->comoAdmin()->get('/api/reportes/registro-ventas/xlsx?mes=2026-11&incluir_notas_venta=1')->assertOk();
        $this->assertStringContainsString('Registro_Ventas_Interno_2026-11.xlsx', $interno->headers->get('Content-Disposition'));

        $rango = $this->comoAdmin()->get('/api/reportes/registro-ventas/csv?desde=2026-11-01&hasta=2026-11-15')->assertOk();
        $this->assertStringContainsString('Registro_Ventas_2026-11-01_al_2026-11-15.csv', $rango->headers->get('Content-Disposition'));

        $paquete = $this->comoAdmin()->get('/api/reportes/registro-ventas/paquete?mes=2026-11')->assertOk();
        $this->assertStringContainsString('Paquete_Contable_2026-11.zip', $paquete->headers->get('Content-Disposition'));
    }

    public function test_un_cliente_no_puede_descargar_el_registro_ni_el_paquete(): void
    {
        $token = $this->crearCliente(['email' => 'otro@boticasanjuan.pe', 'dni' => '30000003', 'telefono' => '987000003'])
            ->createToken('prueba')->plainTextToken;

        foreach (['xlsx', 'paquete', 'csv'] as $formato) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson("/api/reportes/registro-ventas/{$formato}?mes=2026-11")
                ->assertForbidden();
        }
    }

    /** @return array<string, string> */
    private function leerZip(string $binario): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'prueba');
        file_put_contents($ruta, $binario);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($ruta) === true, 'el contenido es un ZIP válido');
        $archivos = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombre = $zip->getNameIndex($i);
            $archivos[$nombre] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($ruta);

        return $archivos;
    }
}
