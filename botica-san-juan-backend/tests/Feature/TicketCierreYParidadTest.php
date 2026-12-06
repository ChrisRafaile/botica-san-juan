<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Usuario;
use App\Services\DatosFiscales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Paridad con el sistema anterior (SYSVGES): el ticket lleva cajero, códigos,
 * recibido/vuelto, teléfono y lema (ITICKET_FAC1), y el cierre de caja tiene
 * su ticket térmico con rangos de comprobantes y cobro por medio (cierre-1).
 */
class TicketCierreYParidadTest extends TestCase
{
    use RefreshDatabase;

    private ?Usuario $admin = null;

    private ?string $token = null;

    private function comoAdmin(): static
    {
        $this->admin ??= $this->crearAdministrador();
        $this->token ??= $this->admin->createToken('pos')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function producto(float $precio, ?string $codigoBarras = null): Producto
    {
        $p = Producto::create([
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '500 mg',
            'laboratorio' => 'Lab', 'presentacion' => 'Caja', 'tipo' => 'medicamento',
            'categoria' => 'General', 'precio' => $precio, 'stock' => 100,
            'codigo_barras' => $codigoBarras,
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'L-'.Str::random(6),
            'cantidad_inicial' => 100, 'cantidad_actual' => 100,
            'fecha_vencimiento' => now()->addYear()->toDateString(), 'estado' => 'activo',
        ]);

        return $p;
    }

    private function vender(Producto $p, int $cantidad, array $pago): array
    {
        return $this->comoAdmin()->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => $cantidad]],
            'pagos' => [$pago],
        ])->assertCreated()->json();
    }

    public function test_el_ticket_lleva_cajero_codigo_recibido_vuelto_telefono_y_lema(): void
    {
        $conCodigo = $this->producto(10.00, '7750182000123');
        $this->comoAdmin();
        $venta = $this->vender($conCodigo, 2, ['medio' => 'efectivo', 'monto' => 20.00, 'monto_recibido' => 50.00]);
        $comprobante = ComprobanteElectronico::where('pedido_id', $venta['data']['id'])->sole();

        $this->comoAdmin()->getJson("/api/facturacion/documentos/{$comprobante->id}/ticket")
            ->assertOk()
            ->assertJsonPath('emisor.telefono', '963341343')
            ->assertJsonPath('emisor.lema', DatosFiscales::LEMA)
            ->assertJsonPath('cajero', $this->admin->nombre)
            ->assertJsonPath('items.0.codigo', '7750182000123')
            ->assertJsonPath('pagos.0.medio', 'efectivo')
            ->assertJsonPath('pagos.0.monto', 20)
            ->assertJsonPath('pagos.0.recibido', 50)
            ->assertJsonPath('pagos.0.vuelto', 30);
    }

    public function test_sin_codigo_de_barras_el_ticket_usa_el_codigo_interno(): void
    {
        $sinCodigo = $this->producto(5.00);
        $venta = $this->vender($sinCodigo, 1, ['medio' => 'yape', 'monto' => 5.00]);
        $comprobante = ComprobanteElectronico::where('pedido_id', $venta['data']['id'])->sole();

        $this->comoAdmin()->getJson("/api/facturacion/documentos/{$comprobante->id}/ticket")
            ->assertJsonPath('items.0.codigo', (string) $sinCodigo->id)
            ->assertJsonPath('pagos.0.recibido', null);
    }

    public function test_el_cierre_resume_el_turno_por_comprobante_y_por_medio(): void
    {
        $p = $this->producto(10.00);
        $sesionId = $this->comoAdmin()->postJson('/api/caja/abrir', ['monto_inicial' => 100])
            ->assertCreated()->json('sesion.id');

        $this->vender($p, 2, ['medio' => 'efectivo', 'monto' => 20.00, 'monto_recibido' => 50.00]);
        $this->vender($p, 1, ['medio' => 'yape', 'monto' => 10.00]);
        $this->vender($p, 3, ['medio' => 'tarjeta', 'monto' => 30.00]);

        $this->comoAdmin()->postJson("/api/caja/{$sesionId}/cerrar", ['monto_contado' => 120])->assertOk();

        $r = $this->comoAdmin()->getJson("/api/caja/{$sesionId}/cierre")
            ->assertOk()
            ->assertJsonPath('sesion.estado', 'cerrada')
            ->assertJsonPath('sesion.cajero', $this->admin->nombre)
            ->assertJsonPath('ventas.cantidad', 3)
            ->assertJsonPath('ventas.total', 60)
            ->assertJsonPath('comprobantes.0.tipo', 'boleta')
            ->assertJsonPath('comprobantes.0.desde', 'B001-00000001')
            ->assertJsonPath('comprobantes.0.hasta', 'B001-00000003')
            ->assertJsonPath('comprobantes.0.cantidad', 3)
            ->assertJsonPath('arqueo.monto_esperado', 120)
            ->assertJsonPath('arqueo.monto_contado', 120)
            ->assertJsonPath('arqueo.diferencia', 0)
            ->assertJsonPath('emisor.telefono', '963341343')
            ->assertJsonPath('ancho_ticket', '80mm');

        $medios = collect($r->json('medios'))->keyBy('medio');
        $this->assertSame(['efectivo', 'yape', 'plin', 'tarjeta'], array_slice($medios->keys()->all(), 0, 4));
        $this->assertEquals(20, $medios['efectivo']['monto']);
        $this->assertEquals(10, $medios['yape']['monto']);
        $this->assertEquals(0, $medios['plin']['monto']);
        $this->assertEquals(30, $medios['tarjeta']['monto']);
        $this->assertEqualsWithDelta(60, $r->json('ventas.gravada') + $r->json('ventas.igv') + $r->json('ventas.exonerada') + $r->json('ventas.inafecta'), 0.01);
    }

    public function test_el_cierre_solo_lo_ve_un_administrador(): void
    {
        $sesionId = $this->comoAdmin()->postJson('/api/caja/abrir', ['monto_inicial' => 0])->json('sesion.id');

        /* El guard recuerda al admin entre peticiones de la misma prueba. */
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$this->crearCliente()->createToken('c')->plainTextToken)
            ->getJson("/api/caja/{$sesionId}/cierre")->assertForbidden();
    }
}
