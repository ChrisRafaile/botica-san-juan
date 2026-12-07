<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Al crear un producto con un código recién escaneado, el panel pide una
 * sugerencia de nombre y marca a bases públicas por medio de la API.
 */
class SugerenciaCodigoBarrasTest extends TestCase
{
    use RefreshDatabase;

    /** EAN-13 con dígito verificador correcto. */
    private const CODIGO = '7751271000017';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private ?string $token = null;

    private function pedir(string $codigo = self::CODIGO)
    {
        $token = $this->token ??= $this->crearAdministrador()->createToken('prueba')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/productos/sugerencia-codigo/{$codigo}");
    }

    public function test_devuelve_nombre_y_marca_de_una_coincidencia_exacta(): void
    {
        Http::fake([
            'world.openfoodfacts.org/*' => Http::response(['status' => 0], 404),
            'world.openbeautyfacts.org/*' => Http::response([
                'status' => 1,
                'code' => self::CODIGO,
                'product' => ['product_name' => 'Protector solar', 'product_name_es' => 'Bloqueador Solar FPS 50', 'brands' => 'Genfar, Otra'],
            ]),
            'world.openproductsfacts.org/*' => Http::response(['status' => 0]),
            'api.upcitemdb.com/*' => Http::response(['code' => 'OK', 'items' => []]),
        ]);

        $this->pedir()
            ->assertOk()
            ->assertJson([
                'encontrado' => true,
                'codigo' => self::CODIGO,
                'nombre' => 'Bloqueador Solar FPS 50',
                'marca' => 'Genfar',
                'fuente' => 'open_beauty_facts',
            ]);
    }

    public function test_un_codigo_distinto_en_la_respuesta_no_cuenta_como_coincidencia(): void
    {
        Http::fake([
            'world.open*' => Http::response([
                'status' => 1,
                'code' => '7750000000017',
                'product' => ['product_name' => 'Otro producto'],
            ]),
            'api.upcitemdb.com/*' => Http::response(['code' => 'OK', 'items' => []]),
        ]);

        $this->pedir()->assertOk()->assertJson(['encontrado' => false]);
    }

    public function test_recurre_a_upcitemdb_si_open_facts_no_lo_tiene(): void
    {
        Http::fake([
            'world.open*' => Http::response(['status' => 0], 404),
            'api.upcitemdb.com/*' => Http::response([
                'code' => 'OK',
                'items' => [['ean' => self::CODIGO, 'title' => 'Alcohol medicinal 70° 1L', 'brand' => 'Portugal']],
            ]),
        ]);

        $this->pedir()->assertOk()->assertJson([
            'encontrado' => true,
            'nombre' => 'Alcohol medicinal 70° 1L',
            'marca' => 'Portugal',
            'fuente' => 'upcitemdb',
        ]);
    }

    public function test_un_codigo_interno_no_consulta_a_terceros(): void
    {
        Http::fake();

        $this->pedir('12345')->assertOk()->assertJson(['encontrado' => false, 'codigo' => '12345']);
        Http::assertNothingSent();
    }

    public function test_recuerda_la_respuesta_y_no_repite_la_consulta(): void
    {
        Http::fake([
            'world.open*' => Http::response(['status' => 0], 404),
            'api.upcitemdb.com/*' => Http::response(['code' => 'OK', 'items' => []]),
        ]);

        $this->pedir()->assertJson(['encontrado' => false]);
        $enviadas = count(Http::recorded());
        $this->pedir()->assertJson(['encontrado' => false]);

        $this->assertSame($enviadas, count(Http::recorded()));
    }

    public function test_exige_sesion_de_administrador(): void
    {
        $this->getJson('/api/productos/sugerencia-codigo/'.self::CODIGO)->assertUnauthorized();
    }
}
