<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\MovimientoCaja;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SerieComprobante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Nota de venta del mostrador: se numera NV01-0000001, descuenta stock por
 * FEFO y entra a la caja, pero no emite comprobante ni va a la SUNAT.
 */
class NotaVentaTest extends TestCase
{
    use RefreshDatabase;

    private ?string $token = null;

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('pos')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** Dos lotes: el que vence antes debe salir primero. */
    private function producto(float $precio = 2.50): Producto
    {
        $p = Producto::create([
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '200 mg', 'codigo_barras' => '7750000000017',
            'laboratorio' => 'Lab', 'presentacion' => 'Caja', 'tipo' => 'medicamento',
            'categoria' => 'General', 'precio' => $precio, 'stock' => 30,
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'TARDE', 'cantidad_inicial' => 20, 'cantidad_actual' => 20,
            'fecha_vencimiento' => now()->addYears(2)->toDateString(), 'estado' => 'activo',
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'PRONTO', 'cantidad_inicial' => 10, 'cantidad_actual' => 10,
            'fecha_vencimiento' => now()->addMonths(6)->toDateString(), 'estado' => 'activo',
        ]);

        return $p;
    }

    private function nota(Producto $p, int $cantidad = 4, array $extra = []): array
    {
        return $extra + [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => $cantidad]],
            'pagos' => [['medio' => 'efectivo', 'monto_recibido' => 20]],
        ];
    }

    public function test_la_nota_se_numera_descuenta_fefo_y_suma_a_la_caja_sin_ir_a_sunat(): void
    {
        Http::fake();
        $p = $this->producto();
        $this->comoAdmin()->postJson('/api/caja/abrir', ['monto_inicial' => 100])->assertCreated();

        $r = $this->comoAdmin()->postJson('/api/pos/ventas', $this->nota($p))->assertCreated();

        $r->assertJsonPath('comprobante', null)
            ->assertJsonPath('nota_venta.tipo', 'nota_venta')
            ->assertJsonPath('nota_venta.numero', 'NV01-0000001')
            ->assertJsonPath('caja_vinculada', true);

        $this->assertSame(0, ComprobanteElectronico::count(), 'La nota no es comprobante electrónico.');
        Http::assertNothingSent();

        $this->assertSame(26, (int) $p->fresh()->stock);
        $this->assertSame(6, (int) Lote::where('codigo_lote', 'PRONTO')->value('cantidad_actual'), 'Sale primero el lote que vence antes.');
        $this->assertSame(20, (int) Lote::where('codigo_lote', 'TARDE')->value('cantidad_actual'));

        $this->assertSame(10.0, (float) MovimientoCaja::where('pedido_id', $r->json('data.id'))->value('monto'));

        $pedido = Pedido::find($r->json('data.id'));
        $this->assertSame('NV01', $pedido->nota_venta_serie);
        $this->assertSame(1, $pedido->nota_venta_numero);
        $this->assertSame(1, (int) SerieComprobante::where('serie', 'NV01')->value('ultimo_numero'));
    }

    public function test_las_notas_siguen_su_propio_correlativo_y_no_gastan_la_b001(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->postJson('/api/pos/ventas', $this->nota($p, 1))->assertJsonPath('nota_venta.numero', 'NV01-0000001');
        $this->comoAdmin()->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape']],
        ])->assertJsonPath('comprobante.numero', 'B001-00000001')->assertJsonPath('nota_venta', null);
        $this->comoAdmin()->postJson('/api/pos/ventas', $this->nota($p, 1))->assertJsonPath('nota_venta.numero', 'NV01-0000002');
    }

    public function test_el_ticket_de_la_nota_lleva_el_encabezado_y_no_lleva_qr(): void
    {
        $p = $this->producto();
        $id = $this->comoAdmin()->postJson('/api/pos/ventas', $this->nota($p, 2))->json('data.id');

        $this->comoAdmin()->getJson("/api/pos/ventas/{$id}/nota-venta/ticket")
            ->assertOk()
            ->assertJsonPath('comprobante.denominacion', 'NOTA DE VENTA')
            ->assertJsonPath('comprobante.identificador', 'NV01-0000001')
            ->assertJsonPath('emisor.ruc', '10075148297')
            ->assertJsonPath('emisor.lema', 'Venta de Productos Farmacéuticos y de Tocador de Calidad y Garantía')
            ->assertJsonPath('qr', null)
            ->assertJsonPath('items.0.codigo', '7750000000017')
            ->assertJsonPath('totales.total', 5)
            ->assertJsonPath('pagos.0.recibido', 20);
    }

    public function test_una_venta_con_boleta_no_tiene_ticket_de_nota(): void
    {
        $p = $this->producto();
        $id = $this->comoAdmin()->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
        ])->json('data.id');

        $this->comoAdmin()->getJson("/api/pos/ventas/{$id}/nota-venta/ticket")->assertNotFound();
    }

    public function test_el_cierre_lista_el_rango_de_notas_y_el_registro_las_incluye_solo_si_se_piden(): void
    {
        $p = $this->producto();
        $sesion = $this->comoAdmin()->postJson('/api/caja/abrir', ['monto_inicial' => 50])->json('sesion.id');
        $this->comoAdmin()->postJson('/api/pos/ventas', $this->nota($p, 1));
        $this->comoAdmin()->postJson('/api/pos/ventas', $this->nota($p, 2));

        $comprobantes = collect($this->comoAdmin()->getJson("/api/caja/{$sesion}/cierre")->assertOk()->json('comprobantes'));
        $nv = $comprobantes->firstWhere('tipo', 'nota_venta');
        $this->assertSame('NV01-0000001', $nv['desde']);
        $this->assertSame('NV01-0000002', $nv['hasta']);
        $this->assertSame(2, $nv['cantidad']);

        $mes = now()->format('Y-m');
        $this->comoAdmin()->getJson("/api/reportes/registro-ventas?mes={$mes}")->assertOk()->assertJsonCount(0, 'data');
        $filas = $this->comoAdmin()->getJson("/api/reportes/registro-ventas?mes={$mes}&incluir_notas_venta=1")
            ->assertOk()->json('data');
        $this->assertCount(2, $filas);
        $this->assertSame(['NV', 'NV01', 1], [$filas[0]['tipo_comprobante'], $filas[0]['serie'], $filas[0]['numero']]);
        $this->assertSame('-', $filas[0]['estado_sunat']);
    }

    public function test_reintentar_la_misma_nota_no_la_duplica(): void
    {
        $p = $this->producto();
        $datos = $this->nota($p, 1, ['uuid_local' => (string) Str::uuid()]);

        $this->comoAdmin()->postJson('/api/pos/ventas', $datos)->assertCreated();
        $this->comoAdmin()->postJson('/api/pos/ventas', $datos)
            ->assertOk()
            ->assertJsonPath('duplicada', true)
            ->assertJsonPath('nota_venta.numero', 'NV01-0000001');

        $this->assertSame(1, Pedido::count());
    }
}
