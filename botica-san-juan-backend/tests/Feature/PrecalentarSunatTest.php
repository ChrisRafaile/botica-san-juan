<?php

namespace Tests\Feature;

use App\Services\SunatClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * La caja despierta al firmante al abrirse para que el primer cobro no pague
 * el arranque en frío de Render (B001-14 quedó pendiente por eso).
 */
class PrecalentarSunatTest extends TestCase
{
    use RefreshDatabase;

    private function configurar(string $modo = 'beta'): void
    {
        config([
            'services.sunat.mode' => $modo,
            'services.sunat.base_url' => 'https://firmante.botica.test',
            'services.sunat.token' => 'token-ficticio',
        ]);
        Http::preventStrayRequests();
    }

    public function test_precalentar_pide_la_salud_del_firmante(): void
    {
        $this->configurar();
        Http::fake(['*/salud' => Http::response(['ok' => true])]);

        $this->assertTrue(app(SunatClient::class)->precalentar());

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === 'https://firmante.botica.test/salud');
    }

    public function test_un_firmante_dormido_no_es_un_error(): void
    {
        $this->configurar();
        Http::fake(fn () => throw new ConnectionException('cURL error 28'));

        $this->assertFalse(app(SunatClient::class)->precalentar());
    }

    public function test_en_simulado_no_sale_a_la_red(): void
    {
        $this->configurar('simulado');

        $this->assertTrue(app(SunatClient::class)->precalentar());
        Http::assertNothingSent();
    }

    public function test_la_ruta_exige_sesion_de_caja(): void
    {
        $this->getJson('/api/pos/precalentar-sunat')->assertUnauthorized();
    }

    public function test_la_ruta_responde_siempre_200(): void
    {
        $this->configurar();
        Http::fake(fn () => throw new ConnectionException('cURL error 28'));
        $token = $this->crearAdministrador()->createToken('pos')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pos/precalentar-sunat')
            ->assertOk()
            ->assertJson(['despierto' => false]);
    }
}
