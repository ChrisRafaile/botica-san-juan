<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cubre los indicadores de monitoreo del SLA (endpoints de salud) y las
 * cabeceras de seguridad exigidas por el RNF-02.
 */
class SaludYSeguridadTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_endpoint_de_salud_responde_ok(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonStructure(['status', 'service', 'timestamp']);
    }

    public function test_el_endpoint_de_salud_de_base_de_datos_responde_ok(): void
    {
        $this->getJson('/api/health/db')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database', 'connected');
    }

    public function test_las_respuestas_incluyen_las_cabeceras_de_seguridad(): void
    {
        $respuesta = $this->getJson('/api/health');

        $respuesta->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $respuesta->assertHeader('X-Content-Type-Options', 'nosniff');
        $respuesta->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_cada_respuesta_lleva_un_identificador_de_peticion(): void
    {
        $respuesta = $this->getJson('/api/health');

        // El middleware AttachRequestId permite correlacionar los registros con
        // los incidentes reportados por el usuario.
        $this->assertNotEmpty(
            $respuesta->headers->get('X-Request-Id') ?? $respuesta->headers->get('X-Request-ID'),
            'La respuesta deberia incluir la cabecera X-Request-Id.'
        );
    }

    public function test_el_preflight_de_google_redirect_permite_la_cabecera_silenciar_aviso(): void
    {
        $origenPermitido = config('cors.allowed_origins.0');
        if (! is_string($origenPermitido) || $origenPermitido === '' || $origenPermitido === '*') {
            $origenPermitido = 'http://localhost:5173';
            config(['cors.allowed_origins' => [$origenPermitido]]);
        }

        $respuesta = $this->withHeaders([
            'Origin' => $origenPermitido,
            'Access-Control-Request-Method' => 'GET',
            'Access-Control-Request-Headers' => 'x-silenciar-aviso',
        ])->options('/api/auth/google/redirect');

        $respuesta->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', $origenPermitido);

        $cabecerasPermitidas = array_map(
            'strtolower',
            array_map('trim', explode(',', (string) $respuesta->headers->get('Access-Control-Allow-Headers')))
        );

        $this->assertContains('x-silenciar-aviso', $cabecerasPermitidas);
    }

    public function test_salud_sirve_para_un_monitor_externo(): void
    {
        config(['queue.default' => 'database']);

        $respuesta = $this->getJson('/api/salud')->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('cola', true)
            ->assertJsonPath('version', config('scramble.info.version'));

        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
    }

    public function test_una_cola_atascada_se_informa_sin_tumbar_la_comprobacion_de_vida(): void
    {
        config(['queue.default' => 'database']);
        \Illuminate\Support\Facades\DB::table('jobs')->insert([
            'queue' => 'correos', 'payload' => '{}', 'attempts' => 0,
            'available_at' => now()->subHour()->timestamp,
            'created_at' => now()->subHour()->timestamp,
        ]);

        $this->getJson('/api/salud')->assertOk()->assertJsonPath('cola', false);
    }

    public function test_vivo_responde_sin_consultar_la_base(): void
    {
        $consultas = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$consultas) {
            $consultas++;
        });

        $respuesta = $this->getJson('/api/vivo')->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame(0, $consultas, '/api/vivo no debe despertar la base de datos');
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
    }
}
