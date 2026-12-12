<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\NotificacionPagoMovil;
use App\Models\PedidoPago;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Avisos reales de Yape y Plin: webhook, lista de la caja y vínculo al cobro.
 */
class PagosMovilesTest extends TestCase
{
    use RefreshDatabase;

    /** Valor de prueba generado al vuelo: ningún secreto real vive en el código. */
    private string $secreto;

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->secreto = Str::random(48);
        config(['services.pagos_moviles.webhook_secret' => $this->secreto]);
    }

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('pos')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function avisoYape(array $cambios = []): array
    {
        return array_merge([
            'app'         => 'com.bcp.innovacxion.yapeapp',
            'titulo'      => 'Confirmación de Pago',
            'texto'       => 'Yape! JUAN CARLOS PEREZ te envió un pago por S/ 0.10. El cód. de seguridad es: 427',
            'recibido_en' => now()->toIso8601String(),
        ], $cambios);
    }

    private function enviar(array $cuerpo, ?string $token = null)
    {
        return $this->withHeader('X-Webhook-Token', $token ?? $this->secreto)
            ->postJson('/api/webhooks/pagos-moviles', $cuerpo);
    }

    private function producto(float $precio): Producto
    {
        $p = Producto::create([
            'nombre' => 'PARACETAMOL '.Str::random(4), 'concentracion' => '500MG', 'laboratorio' => 'Lab',
            'presentacion' => 'Tableta', 'tipo' => 'UNIDAD', 'categoria' => 'General', 'precio' => $precio, 'stock' => 50,
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'L-01', 'cantidad_inicial' => 50, 'cantidad_actual' => 50,
            'fecha_vencimiento' => '2028-12-31', 'estado' => 'activo',
        ]);

        return $p;
    }

    /* ---------------------------------------------------------------- token */

    public function test_token_invalido_responde_401_y_no_guarda_nada(): void
    {
        $this->enviar($this->avisoYape(), 'token-equivocado')->assertStatus(401);

        $this->assertSame(0, NotificacionPagoMovil::count());
    }

    public function test_sin_cabecera_de_token_responde_401(): void
    {
        $this->postJson('/api/webhooks/pagos-moviles', $this->avisoYape())->assertStatus(401);
    }

    public function test_sin_secreto_configurado_el_webhook_rechaza_todo(): void
    {
        config(['services.pagos_moviles.webhook_secret' => null]);

        $this->enviar($this->avisoYape(), '')->assertStatus(401);
        $this->enviar($this->avisoYape(), 'cualquier-cosa')->assertStatus(401);
        $this->assertSame(0, NotificacionPagoMovil::count());
    }

    /* -------------------------------------------------------------- lectura */

    public function test_guarda_un_yape_real_de_diez_centimos(): void
    {
        $r = $this->enviar($this->avisoYape())->assertCreated()
            ->assertJsonPath('guardado', true)
            ->assertJsonPath('billetera', 'yape');

        $aviso = NotificacionPagoMovil::findOrFail($r->json('id'));
        $this->assertSame('0.10', $aviso->monto);
        $this->assertSame('JUAN CARLOS PEREZ', $aviso->remitente);
        $this->assertSame('427', $aviso->codigo_seguridad);
        $this->assertSame('pendiente', $aviso->estado);
        $this->assertNull($aviso->pedido_id);
        $this->assertStringContainsString('te envió un pago por S/ 0.10', $aviso->texto_crudo);
        $this->assertSame(64, strlen($aviso->hash_unico));
    }

    public function test_guarda_un_plin_menor_a_diez_soles(): void
    {
        $this->enviar([
            'app'    => 'pe.com.interbank.mobilebanking',
            'titulo' => 'Plin',
            'texto'  => 'LUIS ALBERTO RAMOS te ha plineado S/ 9.90',
        ])->assertCreated()->assertJsonPath('billetera', 'plin')->assertJsonPath('monto', 9.9);

        $aviso = NotificacionPagoMovil::sole();
        $this->assertSame('LUIS ALBERTO RAMOS', $aviso->remitente);
        $this->assertNull($aviso->codigo_seguridad);
    }

    public function test_usa_el_texto_ampliado_cuando_el_corto_viene_recortado(): void
    {
        $this->enviar($this->avisoYape([
            'texto'       => 'Yape! JUAN CARLOS PEREZ te envió un pago por S/ 0.10…',
            'texto_largo' => 'Yape! JUAN CARLOS PEREZ te envió un pago por S/ 0.10. El cód. de seguridad es: 427',
            'recibido_en' => (string) (now()->getTimestamp() * 1000),
        ]))->assertCreated();

        $this->assertSame('427', NotificacionPagoMovil::sole()->codigo_seguridad);
    }

    public function test_los_marcadores_sin_resolver_de_macrodroid_no_rompen_nada(): void
    {
        $this->enviar($this->avisoYape([
            'texto_largo' => '{not_text_big}',
            'recibido_en' => '{not_timestamp}',
        ]))->assertCreated();

        $this->assertTrue(NotificacionPagoMovil::sole()->recibido_en->isToday());
    }

    public function test_un_pago_enviado_se_contesta_pero_no_se_guarda(): void
    {
        $this->enviar($this->avisoYape(['texto' => 'Yapeaste S/ 3.00 a Rosa M.']))
            ->assertOk()->assertJsonPath('guardado', false);

        $this->assertSame(0, NotificacionPagoMovil::count());
    }

    public function test_el_texto_es_obligatorio(): void
    {
        $this->enviar(['app' => 'com.bcp.innovacxion.yapeapp'])->assertStatus(422);
    }

    /* ----------------------------------------------------------- duplicados */

    public function test_el_mismo_aviso_reenviado_no_se_duplica(): void
    {
        $this->enviar($this->avisoYape())->assertCreated();
        $this->enviar($this->avisoYape())->assertOk()->assertJsonPath('duplicado', true);

        /* Android republica la notificación minutos después: mismo pago. */
        $this->enviar($this->avisoYape(['recibido_en' => now()->addMinutes(3)->toIso8601String()]))
            ->assertOk()->assertJsonPath('duplicado', true);

        $this->assertSame(1, NotificacionPagoMovil::count());
    }

    public function test_dos_pagos_iguales_con_codigo_distinto_son_dos_pagos(): void
    {
        $this->enviar($this->avisoYape())->assertCreated();
        $this->enviar($this->avisoYape([
            'texto' => 'Yape! JUAN CARLOS PEREZ te envió un pago por S/ 0.10. El cód. de seguridad es: 913',
        ]))->assertCreated();

        $this->assertSame(2, NotificacionPagoMovil::count());
    }

    /* ------------------------------------------------------- lista del POS */

    public function test_la_lista_de_la_caja_exige_sesion(): void
    {
        $this->getJson('/api/pos/pagos-moviles/recientes')->assertStatus(401);
    }

    public function test_la_caja_ve_solo_los_pendientes_de_los_ultimos_15_minutos(): void
    {
        $this->enviar($this->avisoYape())->assertCreated();
        $this->enviar($this->avisoYape([
            'texto'       => 'Rosa M. te envió un pago por S/ 4.00. El cód. de seguridad es: 111',
            'recibido_en' => now()->subMinutes(40)->toIso8601String(),
        ]))->assertCreated();
        $vinculado = $this->enviar($this->avisoYape([
            'texto' => 'Pedro te envió un pago por S/ 2.00. El cód. de seguridad es: 222',
        ]))->assertCreated()->json('id');
        NotificacionPagoMovil::whereKey($vinculado)->update(['estado' => 'vinculado']);

        $r = $this->comoAdmin()->getJson('/api/pos/pagos-moviles/recientes')->assertOk();

        $this->assertCount(1, $r->json('data'));
        $r->assertJsonPath('data.0.monto', 0.1)
            ->assertJsonPath('data.0.remitente', 'JUAN CARLOS PEREZ')
            ->assertJsonPath('data.0.codigo_seguridad', '427')
            ->assertJsonPath('ventana_minutos', 15);
        $this->assertIsInt($r->json('data.0.segundos_transcurridos'));
    }

    public function test_un_aviso_se_puede_descartar(): void
    {
        $id = $this->enviar($this->avisoYape())->json('id');

        $this->comoAdmin()->postJson("/api/pos/pagos-moviles/{$id}/descartar")->assertOk()
            ->assertJsonPath('estado', 'descartado');
        $this->comoAdmin()->postJson("/api/pos/pagos-moviles/{$id}/descartar")->assertStatus(409);
        $this->comoAdmin()->getJson('/api/pos/pagos-moviles/recientes')->assertJsonCount(0, 'data');
    }

    /* ----------------------------------------------------------- vínculo */

    public function test_el_cobro_con_yape_vincula_el_aviso_y_guarda_remitente_y_codigo(): void
    {
        Http::fake();
        $producto = $this->producto(0.10);
        $avisoId  = $this->enviar($this->avisoYape())->json('id');

        $r = $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'notificacion_id' => $avisoId]],
        ])->assertCreated();

        $r->assertJsonPath('data.pagos.0.pago_movil_vinculado', true)
            ->assertJsonPath('data.pagos.0.remitente', 'JUAN CARLOS PEREZ')
            ->assertJsonPath('data.pagos.0.codigo_seguridad', '427');

        $aviso = NotificacionPagoMovil::findOrFail($avisoId);
        $this->assertSame('vinculado', $aviso->estado);
        $this->assertSame($r->json('data.id'), $aviso->pedido_id);

        $pago = PedidoPago::where('pedido_id', $r->json('data.id'))->sole();
        $this->assertSame($avisoId, $pago->notificacion_pago_movil_id);
        $this->assertSame('427', $pago->codigo_seguridad);

        /* Ya no se ofrece en la caja. */
        $this->comoAdmin()->getJson('/api/pos/pagos-moviles/recientes')->assertJsonCount(0, 'data');
    }

    public function test_un_aviso_ya_vinculado_no_se_usa_dos_veces_pero_la_venta_se_cobra(): void
    {
        Http::fake();
        $producto = $this->producto(0.10);
        $avisoId  = $this->enviar($this->avisoYape())->json('id');
        $venta = fn () => $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'notificacion_id' => $avisoId]],
        ]);

        $primera = $venta()->assertCreated()->json('data.id');
        $segunda = $venta()->assertCreated()->assertJsonPath('data.pagos.0.pago_movil_vinculado', false)->json('data.id');

        $this->assertNotSame($primera, $segunda);
        $this->assertSame($primera, NotificacionPagoMovil::findOrFail($avisoId)->pedido_id);
    }

    public function test_si_el_monto_no_coincide_no_se_vincula_y_la_venta_sigue(): void
    {
        Http::fake();
        $producto = $this->producto(5.00);
        $avisoId  = $this->enviar($this->avisoYape())->json('id');

        $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'notificacion_id' => $avisoId]],
        ])->assertCreated()->assertJsonPath('data.pagos.0.pago_movil_vinculado', false);

        $this->assertSame('pendiente', NotificacionPagoMovil::findOrFail($avisoId)->estado);
    }

    public function test_sin_aviso_el_cobro_con_yape_funciona_como_siempre(): void
    {
        Http::fake();
        $producto = $this->producto(3.50);

        $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'referencia' => '123456']],
        ])->assertCreated()
            ->assertJsonPath('data.pagos.0.referencia', '123456')
            ->assertJsonPath('data.pagos.0.pago_movil_vinculado', false);
    }

    public function test_el_aviso_no_se_vincula_a_un_pago_en_efectivo(): void
    {
        Http::fake();
        $producto = $this->producto(0.10);
        $avisoId  = $this->enviar($this->avisoYape())->json('id');

        $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'efectivo', 'notificacion_id' => $avisoId]],
        ])->assertCreated();

        $this->assertSame('pendiente', NotificacionPagoMovil::findOrFail($avisoId)->estado);
    }
}
