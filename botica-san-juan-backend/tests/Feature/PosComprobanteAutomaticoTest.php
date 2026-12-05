<?php

namespace Tests\Feature;

use App\Jobs\EnviarComprobanteASunat;
use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Pedido;
use App\Models\Producto;
use App\Services\ComprobanteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cobrar en el POS emite el comprobante y lo envía a SUNAT en el acto.
 *
 * SUNAT_MODE es `simulado` en las pruebas (phpunit.xml): el simulador acepta.
 */
class PosComprobanteAutomaticoTest extends TestCase
{
    use RefreshDatabase;

    private ?string $token = null;

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('pos')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function producto(float $precio = 10.0, int $stock = 200): Producto
    {
        $p = Producto::create([
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '500 mg',
            'laboratorio' => 'Lab', 'presentacion' => 'Caja', 'tipo' => 'medicamento',
            'categoria' => 'General', 'precio' => $precio, 'stock' => $stock,
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'L-'.Str::random(6),
            'cantidad_inicial' => $stock, 'cantidad_actual' => $stock,
            'fecha_vencimiento' => now()->addYear()->toDateString(), 'estado' => 'activo',
        ]);

        return $p;
    }

    private function venta(Producto $p, int $cantidad, array $extra = []): array
    {
        return $extra + [
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => $cantidad]],
            'pagos' => [['medio' => 'tarjeta']],
        ];
    }

    public function test_cobrar_emite_boleta_y_la_envia_a_sunat(): void
    {
        $p = $this->producto();

        $r = $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 2))->assertCreated();

        $r->assertJsonPath('comprobante.tipo', 'boleta')
            ->assertJsonPath('comprobante.numero', 'B001-00000001')
            ->assertJsonPath('comprobante.estado_sunat', 'aceptada');

        $doc = ComprobanteElectronico::sole();
        $this->assertSame($r->json('data.id'), $doc->pedido_id);
        $this->assertSame('aceptada', $doc->estado_sunat);
        $this->assertNotNull($doc->fecha_envio_sunat);
    }

    public function test_factura_con_ruc_y_razon_social(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 1, [
            'tipo_comprobante' => 'factura',
            'cliente_tipo_documento' => 'ruc',
            'cliente_documento' => '20123456789',
            'cliente_nombre' => 'CLINICA SAN JUAN SAC',
        ]))->assertCreated()
            ->assertJsonPath('comprobante.numero', 'F001-00000001');

        $doc = ComprobanteElectronico::sole();
        $this->assertSame('factura', $doc->tipo_comprobante);
        $this->assertSame('CLINICA SAN JUAN SAC', $doc->cliente_nombre);
        $this->assertSame('20123456789', $doc->cliente_documento);
    }

    public function test_cliente_con_ruc_puede_pedir_boleta(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 1, [
            'tipo_comprobante' => 'boleta',
            'cliente_tipo_documento' => 'ruc',
            'cliente_documento' => '20123456789',
            'cliente_nombre' => 'EMPRESA SAC',
        ]))->assertCreated()->assertJsonPath('comprobante.tipo', 'boleta');
    }

    public function test_factura_sin_ruc_no_registra_la_venta_ni_gasta_correlativo(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 1, [
            'tipo_comprobante' => 'factura',
            'cliente_tipo_documento' => 'dni',
            'cliente_documento' => '45678912',
            'cliente_nombre' => 'Juan',
        ]))->assertStatus(422)->assertJsonPath('error_comprobante', true);

        $this->assertSame(0, Pedido::count(), 'la venta se revierte entera');
        $this->assertSame(0, ComprobanteElectronico::count());
        $this->assertSame(200, (int) $p->fresh()->stock, 'el stock no se descuenta');
    }

    public function test_factura_sin_razon_social_se_rechaza(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 1, [
            'tipo_comprobante' => 'factura',
            'cliente_tipo_documento' => 'ruc',
            'cliente_documento' => '20123456789',
        ]))->assertStatus(422)->assertJsonPath('message', 'La factura exige la razón social del cliente.');
    }

    public function test_boleta_de_mas_de_700_exige_documento(): void
    {
        $p = $this->producto(precio: 100.0);

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 8))
            ->assertStatus(422)->assertJsonPath('error_comprobante', true);
        $this->assertSame(0, Pedido::count());

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 8, [
            'cliente_tipo_documento' => 'dni',
            'cliente_documento' => '45678912',
            'cliente_nombre' => 'Ana',
        ]))->assertCreated()->assertJsonPath('comprobante.tipo', 'boleta');
    }

    public function test_si_sunat_no_responde_la_venta_queda_y_el_comprobante_pendiente(): void
    {
        config([
            'services.sunat.mode' => 'beta',
            'services.sunat.base_url' => 'https://firmante.test',
            'services.sunat.token' => 'token',
        ]);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->venta($p, 1))
            ->assertCreated()
            ->assertJsonPath('comprobante.estado_sunat', 'pendiente');

        $doc = ComprobanteElectronico::sole();
        $this->assertSame('pendiente', $doc->estado_sunat);
        $this->assertNull($doc->envio_en_curso_desde, 'queda libre para reintentar');
        $this->assertSame(1, Pedido::count());
    }

    public function test_reintento_con_el_mismo_uuid_devuelve_el_mismo_comprobante(): void
    {
        $p = $this->producto();
        $venta = $this->venta($p, 1, ['uuid_local' => (string) Str::uuid()]);

        $primero = $this->comoAdmin()->postJson('/api/pos/ventas', $venta)->assertCreated()->json('comprobante.numero');
        $this->comoAdmin()->postJson('/api/pos/ventas', $venta)->assertOk()
            ->assertJsonPath('duplicada', true)
            ->assertJsonPath('comprobante.numero', $primero);

        $this->assertSame(1, ComprobanteElectronico::count());
    }

    public function test_venta_offline_respeta_el_cliente_y_encola_el_envio(): void
    {
        Queue::fake();
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/v1/ventas/sincronizar', ['ventas' => [[
            'uuid_local' => (string) Str::uuid(),
            'registrada_en' => now()->subHour()->toIso8601String(),
            'tipo_comprobante' => 'factura',
            'cliente' => ['nombre' => 'FARMA SAC', 'documento' => '20123456789', 'tipo_documento' => 'ruc'],
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'efectivo']],
        ]]])->assertOk();

        $doc = ComprobanteElectronico::sole();
        $this->assertSame('F001', $doc->serie);
        $this->assertSame('FARMA SAC', $doc->cliente_nombre);
        Queue::assertPushed(EnviarComprobanteASunat::class);
    }

    public function test_venta_offline_con_factura_invalida_cae_a_boleta_sin_perder_la_venta(): void
    {
        Queue::fake();
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/v1/ventas/sincronizar', ['ventas' => [[
            'uuid_local' => (string) Str::uuid(),
            'registrada_en' => now()->subHour()->toIso8601String(),
            'tipo_comprobante' => 'factura',
            'cliente' => ['nombre' => 'Juan', 'documento' => '45678912', 'tipo_documento' => 'dni'],
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
        ]]])->assertOk();

        $this->assertSame('B001', ComprobanteElectronico::sole()->serie);
    }

    public function test_generar_desde_pedidos_usa_los_datos_del_pedido(): void
    {
        Pedido::create([
            'fecha_pedido' => now(), 'total' => 900, 'estado' => 'completado',
            'cliente_nombre' => 'Maria', 'cliente_documento' => '45678912', 'cliente_tipo_documento' => 'dni',
        ]);
        Pedido::create([
            'fecha_pedido' => now(), 'total' => 30, 'estado' => 'completado',
            'cliente_nombre' => 'DROGUERIA SAC', 'cliente_documento' => '20123456789', 'cliente_tipo_documento' => 'ruc',
        ]);

        $this->comoAdmin()->postJson('/api/facturacion/generar-desde-pedidos')->assertOk()->assertJsonPath('created', 2);

        $boleta = ComprobanteElectronico::where('cliente_documento', '45678912')->sole();
        $this->assertSame('boleta', $boleta->tipo_comprobante, 'S/ 900 con DNI es boleta, no factura');
        $this->assertSame('Maria', $boleta->cliente_nombre);

        $factura = ComprobanteElectronico::where('cliente_documento', '20123456789')->sole();
        $this->assertSame('factura', $factura->tipo_comprobante);
        $this->assertSame('DROGUERIA SAC', $factura->cliente_nombre);
    }

    public function test_un_dni_no_se_toma_por_ruc(): void
    {
        $pedido = new Pedido(['cliente_tipo_documento' => 'dni', 'cliente_documento' => '20123456789', 'total' => 10]);
        $this->assertSame('boleta', app(ComprobanteService::class)->resolverTipo($pedido));
    }
}
