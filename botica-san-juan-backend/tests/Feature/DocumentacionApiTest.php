<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * La descarga del esquema OpenAPI sale de la cache de Scramble.
 *
 * En Render, generarlo por peticion tardaba unos 30 s y chocaba con
 * max_execution_time: /docs/api y /docs/openapi.json respondian 500. El
 * arranque del contenedor llena la cache con `scramble:cache`; esta prueba
 * comprueba que, con la cache llena, la ruta la sirve completa y vigente.
 */
class DocumentacionApiTest extends TestCase
{
    public function test_el_esquema_se_sirve_desde_la_cache_de_scramble(): void
    {
        config(['scramble.cache.store' => 'array']);

        $this->assertSame(0, Artisan::call('scramble:cache'));

        $respuesta = $this->get('/docs/openapi.json')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=openapi.json');

        $documento = $respuesta->json();

        $this->assertSame('3.1.0', $documento['openapi']);
        $this->assertSame('API Botica San Juan', $documento['info']['title']);
        $this->assertSame(config('scramble.info.version'), $documento['info']['version']);
        $this->assertArrayHasKey('/pos/verificar', $documento['paths']);
    }
}
