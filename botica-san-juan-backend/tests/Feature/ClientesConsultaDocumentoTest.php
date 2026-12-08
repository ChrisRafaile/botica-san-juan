<?php

namespace Tests\Feature;

use App\Models\Cliente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Clientes de mostrador y consulta de DNI (RENIEC) / RUC (SUNAT) vía Decolecta.
 * El servicio externo siempre se simula: ninguna prueba sale a internet.
 */
class ClientesConsultaDocumentoTest extends TestCase
{
    use RefreshDatabase;

    private const RUC = '20100070970';

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.decolecta.token' => 'token-de-prueba', 'services.decolecta.url' => 'https://api.decolecta.test']);
    }

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('panel')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    public function test_sin_token_responde_503_y_lo_dice_claro(): void
    {
        config(['services.decolecta.token' => null]);
        Http::fake();

        $this->comoAdmin()->getJson('/api/clientes/consultar/dni/45678912')
            ->assertStatus(503)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'DECOLECTA_TOKEN'));

        Http::assertNothingSent();
    }

    public function test_un_ruc_consulta_sunat_con_direccion_y_ubigeo(): void
    {
        Http::fake(['api.decolecta.test/v1/sunat/ruc*' => Http::response([
            'razon_social' => 'DROGUERIA EJEMPLO S.A.C.', 'numero_documento' => self::RUC,
            'estado' => 'ACTIVO', 'condicion' => 'HABIDO', 'direccion' => 'AV. LOS OLIVOS 123',
            'distrito' => 'LOS OLIVOS', 'provincia' => 'LIMA', 'departamento' => 'LIMA', 'ubigeo' => '150117',
        ])]);

        $this->comoAdmin()->getJson('/api/clientes/consultar/ruc/'.self::RUC)
            ->assertOk()
            ->assertJsonPath('data.nombre', 'DROGUERIA EJEMPLO S.A.C.')
            ->assertJsonPath('data.direccion', 'AV. LOS OLIVOS 123')
            ->assertJsonPath('data.ubigeo', '150117')
            ->assertJsonPath('data.estado_sunat', 'ACTIVO')
            ->assertJsonPath('data.fuente', 'sunat');

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer token-de-prueba')
            && str_contains($r->url(), 'numero='.self::RUC));
    }

    public function test_un_dni_arma_el_nombre_de_reniec_y_la_segunda_vez_usa_la_cache(): void
    {
        Http::fake(['api.decolecta.test/v1/reniec/dni*' => Http::response([
            'first_name' => 'JUAN CARLOS', 'first_last_name' => 'PEREZ', 'second_last_name' => 'QUISPE', 'document_number' => '45678912',
        ])]);

        $this->comoAdmin()->getJson('/api/clientes/consultar/dni/45678912')
            ->assertOk()->assertJsonPath('data.nombre', 'PEREZ QUISPE JUAN CARLOS')->assertJsonPath('data.fuente', 'reniec');
        $this->comoAdmin()->getJson('/api/clientes/consultar/dni/45678912')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_un_cliente_ya_guardado_no_gasta_consulta(): void
    {
        Http::fake();
        Cliente::create(['tipo_documento' => 'dni', 'numero_documento' => '45678912', 'nombre' => 'JUAN PEREZ']);

        $this->comoAdmin()->getJson('/api/clientes/consultar/dni/45678912')
            ->assertOk()->assertJsonPath('data.fuente', 'clientes')->assertJsonPath('data.nombre', 'JUAN PEREZ');

        Http::assertNothingSent();
    }

    public function test_ruc_invalido_422_y_no_encontrado_404(): void
    {
        Http::fake(['*' => Http::response(['message' => 'not found'], 404)]);

        $this->comoAdmin()->getJson('/api/clientes/consultar/ruc/20100070971')->assertStatus(422);
        $this->comoAdmin()->getJson('/api/clientes/consultar/dni/11111111')->assertStatus(404);
    }

    public function test_guardar_es_crear_o_actualizar_por_documento(): void
    {
        $datos = ['tipo_documento' => 'ruc', 'numero_documento' => self::RUC, 'nombre' => 'DROGUERIA EJEMPLO S.A.C.', 'direccion' => 'AV. 1'];

        $id = $this->comoAdmin()->postJson('/api/clientes', $datos)->assertCreated()->json('data.id');
        $this->comoAdmin()->postJson('/api/clientes', ['direccion' => 'AV. 2'] + $datos)->assertOk()->assertJsonPath('data.id', $id);

        $this->assertSame(1, Cliente::count());
        $this->assertSame('AV. 2', Cliente::find($id)->direccion);
        $this->comoAdmin()->getJson('/api/clientes?q=ejemplo')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_rechaza_un_documento_invalido_al_guardar(): void
    {
        $this->comoAdmin()->postJson('/api/clientes', ['tipo_documento' => 'dni', 'numero_documento' => '123', 'nombre' => 'X'])
            ->assertStatus(422);
        $this->comoAdmin()->postJson('/api/clientes', ['tipo_documento' => 'ruc', 'numero_documento' => '20100070971', 'nombre' => 'X'])
            ->assertStatus(422);
    }

    public function test_sin_sesion_no_hay_consulta(): void
    {
        $this->getJson('/api/clientes/consultar/dni/45678912')->assertUnauthorized();
    }
}
