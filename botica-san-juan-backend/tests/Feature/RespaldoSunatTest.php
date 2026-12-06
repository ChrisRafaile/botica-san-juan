<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Pedido;
use App\Models\Usuario;
use App\Services\Sunat\EnvioComprobante;
use App\Services\Sunat\PayloadComprobante;
use App\Services\Sunat\RespaldoComprobante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\DatosFiscalesDesdeConfiguracion;
use Tests\TestCase;

/**
 * XML firmado y CDR que sobreviven al disco efímero de Render, envío
 * idempotente a la SUNAT y receptor «sin documento» del Catálogo 06.
 *
 * El CDR de prueba es el real de la B001-12 de beta (RUC de pruebas
 * 20000000001), tal como quedó guardado en `sunat_response`.
 */
class RespaldoSunatTest extends TestCase
{
    use DatosFiscalesDesdeConfiguracion;
    use RefreshDatabase;

    private ?Usuario $cliente = null;

    private ?string $tokenAdmin = null;

    private const XML_FIRMADO = '<?xml version="1.0" encoding="UTF-8"?><Invoice><ds:Signature>firma</ds:Signature><cbc:ID>B001-12</cbc:ID></Invoice>';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'company.ruc' => '20000000001',
            'services.sunat.mode' => 'beta',
            'services.sunat.base_url' => 'https://firmante.test',
            'services.sunat.token' => 'token-prueba',
        ]);
        /* El CDR de la fixture es del emisor de homologación 20000000001. */
        $this->usarDatosFiscalesDeConfiguracion();
    }

    private function cdrBase64(): string
    {
        return trim((string) file_get_contents(base_path('tests/Fixtures/sunat/R-20000000001-03-B001-12.zip.b64')));
    }

    /** Respuesta del microservicio tal como la arma EnvioSunat::respuesta(). */
    private function respuestaFirmante(bool $conXml = true): array
    {
        $interno = [
            'status' => 'aceptada',
            'code' => '0',
            'message' => 'La Boleta numero B001-12, ha sido aceptada',
            'cdr_base64' => $this->cdrBase64(),
            'notas' => [],
        ];

        if ($conXml) {
            $interno['xml_firmado_base64'] = base64_encode(self::XML_FIRMADO);
            $interno['xml_firmado_sha256'] = hash('sha256', self::XML_FIRMADO);
        }

        return ['ok' => true, 'status' => 'aceptada', 'code' => '0', 'message' => $interno['message'], 'ticket' => null, 'response' => $interno];
    }

    private function crearComprobante(array $atributos = [], array $pedido = []): ComprobanteElectronico
    {
        $this->cliente ??= $this->crearCliente();

        $p = Pedido::create($pedido + [
            'usuario_id' => $this->cliente->id,
            'fecha_pedido' => now(),
            'total' => 8.00,
            'estado' => 'completado',
            'cliente_tipo_documento' => 'sin_documento',
        ]);

        return ComprobanteElectronico::create($atributos + [
            'pedido_id' => $p->id,
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'numero' => 12,
            'cliente_nombre' => 'Cliente',
            'cliente_documento' => null,
            'total' => 8.00,
            'estado_sunat' => 'pendiente',
            'fecha_emision' => now(),
        ]);
    }

    private function comoAdmin(): static
    {
        $this->tokenAdmin ??= $this->crearAdministrador()->createToken('prueba')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->tokenAdmin}");
    }

    public function test_el_envio_guarda_xml_firmado_y_cdr_en_base_y_disco(): void
    {
        Http::fake(['*/comprobantes' => Http::response($this->respuestaFirmante())]);
        $doc = $this->crearComprobante();

        $this->comoAdmin()
            ->postJson("/api/facturacion/documentos/{$doc->id}/enviar-sunat")
            ->assertOk()
            ->assertJsonPath('documento.sunatStatus', 'aceptada');

        $doc->refresh();
        $hash = hash('sha256', self::XML_FIRMADO);

        $this->assertSame('aceptada', $doc->estado_sunat);
        $this->assertSame('0', $doc->codigo_respuesta_sunat);
        $this->assertSame('La Boleta numero B001-12, ha sido aceptada', $doc->mensaje_sunat);
        $this->assertSame(self::XML_FIRMADO, $doc->xml_firmado);
        $this->assertSame($hash, $doc->xml_firmado_sha256);
        $this->assertSame($hash, $doc->hash_documento, 'el hash es el del XML firmado, no uno inventado');
        $this->assertSame($this->cdrBase64(), $doc->cdr_zip_base64);
        $this->assertSame(hash('sha256', base64_decode($this->cdrBase64())), $doc->cdr_hash);
        $this->assertNotNull($doc->cdr_recibido_en);
        $this->assertNull($doc->envio_en_curso_desde);

        Storage::disk('local')->assertExists($doc->cdr_path);
        Storage::disk('local')->assertExists($doc->xml_path);

        // Los binarios viven en sus columnas, no duplicados en el JSON.
        $this->assertSame('[guardado en columna]', $doc->sunat_response['response']['cdr_base64']);
        $this->assertSame('[guardado en columna]', $doc->sunat_response['response']['xml_firmado_base64']);
    }

    public function test_xml_y_cdr_se_descargan_aunque_el_disco_se_haya_vaciado(): void
    {
        Http::fake(['*/comprobantes' => Http::response($this->respuestaFirmante())]);
        $doc = $this->crearComprobante();
        $this->comoAdmin()->postJson("/api/facturacion/documentos/{$doc->id}/enviar-sunat")->assertOk();
        $doc->refresh();

        // Lo que hace un redespliegue en Render.
        Storage::disk('local')->delete([$doc->cdr_path, $doc->xml_path]);

        $xml = $this->comoAdmin()->get("/api/facturacion/documentos/{$doc->id}/xml");
        $xml->assertOk()->assertHeader('X-Documento-Firmado', 'si');
        $this->assertSame(self::XML_FIRMADO, $xml->getContent());

        $cdr = $this->comoAdmin()->get("/api/facturacion/documentos/{$doc->id}/cdr");
        $cdr->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertSame(base64_decode($this->cdrBase64()), $cdr->getContent());

        // La lectura repone la caché en disco.
        Storage::disk('local')->assertExists($doc->cdr_path);
    }

    public function test_un_comprobante_aceptado_no_se_reenvia(): void
    {
        Http::fake(['*/comprobantes' => Http::response($this->respuestaFirmante())]);
        $doc = $this->crearComprobante();

        $this->comoAdmin()->postJson("/api/facturacion/documentos/{$doc->id}/enviar-sunat")->assertOk();
        $this->comoAdmin()->postJson("/api/facturacion/documentos/{$doc->id}/enviar-sunat")
            ->assertOk()
            ->assertJsonPath('message', 'El comprobante ya fue aceptado por SUNAT; no se reenvia.');

        Http::assertSentCount(1);
    }

    public function test_un_envio_en_curso_bloquea_el_segundo_clic(): void
    {
        Http::fake();
        $doc = $this->crearComprobante(['envio_en_curso_desde' => now()->subSeconds(3)]);

        $this->comoAdmin()->postJson("/api/facturacion/documentos/{$doc->id}/enviar-sunat")
            ->assertStatus(409)
            ->assertJsonPath('documento.sunatStatus', 'pendiente');

        Http::assertNothingSent();
    }

    public function test_una_reserva_caducada_no_bloquea_para_siempre(): void
    {
        Http::fake(['*/comprobantes' => Http::response($this->respuestaFirmante())]);
        $doc = $this->crearComprobante(['envio_en_curso_desde' => now()->subMinutes(10)]);

        $this->comoAdmin()->postJson("/api/facturacion/documentos/{$doc->id}/enviar-sunat")
            ->assertOk()
            ->assertJsonPath('documento.sunatStatus', 'aceptada');

        Http::assertSentCount(1);
    }

    public function test_si_el_envio_lanza_una_excepcion_se_libera_la_reserva(): void
    {
        Http::fake(fn () => throw new RuntimeException('caida de red'));
        $doc = $this->crearComprobante();

        try {
            app(EnvioComprobante::class)->enviar($doc->id);
            $this->fail('Se esperaba la excepcion del cliente HTTP.');
        } catch (RuntimeException) {
        }

        $this->assertNull($doc->fresh()->envio_en_curso_desde);
    }

    public function test_un_5xx_del_firmante_queda_pendiente_no_rechazado(): void
    {
        Http::fake(['*/comprobantes' => Http::response(['ok' => false, 'status' => 'pendiente', 'code' => 'CFG'], 500)]);
        $doc = $this->crearComprobante();

        app(EnvioComprobante::class)->enviar($doc->id);

        $doc->refresh();
        $this->assertSame('pendiente', $doc->estado_sunat);
        $this->assertNull($doc->envio_en_curso_desde);
    }

    public function test_el_relleno_recupera_el_cdr_guardado_solo_en_la_respuesta(): void
    {
        // Así quedó la B001-12: respuesta entera en JSON, sin rutas ni hash.
        $doc = $this->crearComprobante([
            'estado_sunat' => 'aceptada',
            'codigo_respuesta_sunat' => '0',
            'fecha_envio_sunat' => now()->subDay(),
            'sunat_response' => $this->respuestaFirmante(conXml: false),
        ]);

        $this->assertSame(1, app(RespaldoComprobante::class)->rellenarPendientes());
        $this->assertSame(0, app(RespaldoComprobante::class)->rellenarPendientes(), 'idempotente');

        $doc->refresh();
        $this->assertSame('facturacion/cdr/R-20000000001-03-B001-00000012.zip', $doc->cdr_path);
        $this->assertSame($this->cdrBase64(), $doc->cdr_zip_base64);
        $this->assertSame(hash('sha256', base64_decode($this->cdrBase64())), $doc->cdr_hash);
        $this->assertNotNull($doc->cdr_recibido_en);
        $this->assertSame('aceptada', $doc->estado_sunat);

        $this->comoAdmin()->get("/api/facturacion/documentos/{$doc->id}/cdr")->assertOk();

        // Su XML firmado nunca salió del microservicio: no se fabrica otro.
        $this->comoAdmin()->getJson("/api/facturacion/documentos/{$doc->id}/xml")
            ->assertNotFound()
            ->assertJsonPath('estado_sunat', 'aceptada');
    }

    public function test_sin_envio_real_el_xml_sigue_siendo_la_representacion_interna(): void
    {
        $doc = $this->crearComprobante();

        $this->comoAdmin()->get("/api/facturacion/documentos/{$doc->id}/xml")
            ->assertOk()
            ->assertHeader('X-Documento-Firmado', 'no');
    }

    public function test_la_boleta_sin_documento_declara_receptor_tipo_0(): void
    {
        $sinDocumento = $this->crearComprobante();
        $this->assertSame('0', app(PayloadComprobante::class)->desde($sinDocumento)['cliente_tipo_doc']);

        $conDni = $this->crearComprobante(
            ['numero' => 13, 'cliente_documento' => '45678912'],
            ['cliente_tipo_documento' => 'dni'],
        );
        $this->assertSame('1', app(PayloadComprobante::class)->desde($conDni)['cliente_tipo_doc']);

        // Un DNI sin número no identifica a nadie: también es '0'.
        $dniVacio = $this->crearComprobante(['numero' => 14], ['cliente_tipo_documento' => 'dni']);
        $this->assertSame('0', app(PayloadComprobante::class)->desde($dniVacio)['cliente_tipo_doc']);
    }

    public function test_el_payload_enviado_al_firmante_lleva_el_tipo_0(): void
    {
        Http::fake(['*/comprobantes' => Http::response($this->respuestaFirmante())]);
        $doc = $this->crearComprobante();

        app(EnvioComprobante::class)->enviar($doc->id);

        Http::assertSent(fn (Request $r) => $r['cliente_tipo_doc'] === '0' && $r['serie'] === 'B001');
    }
}
