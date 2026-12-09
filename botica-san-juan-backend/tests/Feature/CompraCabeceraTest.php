<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cabecera de la compra con paridad SYSVGES: tipo de documento, fecha de
 * ingreso, descuento global (% o S/), percepción y flete.
 */
class CompraCabeceraTest extends TestCase
{
    use RefreshDatabase;

    private ?string $token = null;

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('panel')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function datos(array $extra = []): array
    {
        $p = Producto::create([
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '120 mg', 'laboratorio' => 'Lab',
            'presentacion' => 'Caja', 'tipo' => 'CAJA', 'categoria' => 'General', 'precio' => 3.00, 'stock' => 0,
        ]);
        $prov = Proveedor::create(['nombre' => 'Droguería Lima', 'activo' => true]);

        return $extra + [
            'proveedor_id' => $prov->id, 'fecha_compra' => '2026-12-08', 'condicion_pago' => 'contado',
            'precios_incluyen_igv' => true,
            'items' => [['producto_id' => $p->id, 'cantidad' => 2, 'factor' => 10, 'costo_unitario' => 100, 'codigo_lote' => 'L1', 'fecha_vencimiento' => '2028-01-31']],
        ];
    }

    public function test_sin_campos_nuevos_la_compra_queda_como_antes(): void
    {
        $this->comoAdmin()->postJson('/api/compras', $this->datos())->assertCreated()
            ->assertJsonPath('tipo_documento', 'factura')
            ->assertJsonPath('total', '200.00')
            ->assertJsonPath('detalles.0.costo_unitario_base', '10.0000');
    }

    public function test_descuento_en_porcentaje_percepcion_y_flete(): void
    {
        $r = $this->comoAdmin()->postJson('/api/compras', $this->datos([
            'tipo_documento' => 'boleta', 'fecha_ingreso' => '2026-12-09',
            'descuento_tipo' => 'pct', 'descuento_valor' => 10, 'percepcion_pct' => 2, 'flete' => 15,
        ]))->assertCreated();

        /* 200 − 10 % = 180; percepción 2 % de 180 = 3.60; + flete 15 = 198.60 */
        $r->assertJsonPath('tipo_documento', 'boleta')
            ->assertJsonPath('descuento_monto', '20.00')
            ->assertJsonPath('percepcion_monto', '3.60')
            ->assertJsonPath('total', '198.60')
            /* El costo real por unidad baja con el descuento y sube con el flete: (180 + 15) / 20 */
            ->assertJsonPath('detalles.0.costo_unitario_base', '9.7500');
        $this->assertStringStartsWith('2026-12-09', (string) $r->json('fecha_ingreso'));
    }

    public function test_campos_de_cabecera_vacios_toman_el_valor_por_defecto(): void
    {
        $this->comoAdmin()->postJson('/api/compras', $this->datos([
            'tipo_documento' => '', 'condicion_pago' => '', 'descuento_tipo' => '', 'descuento_valor' => '',
            'percepcion_pct' => '', 'flete' => '',
        ]))->assertCreated()
            ->assertJsonPath('tipo_documento', 'factura')
            ->assertJsonPath('condicion_pago', 'contado')
            ->assertJsonPath('total', '200.00');
    }

    public function test_descuento_en_soles_no_pasa_del_total(): void
    {
        $this->comoAdmin()->postJson('/api/compras', $this->datos(['descuento_tipo' => 'monto', 'descuento_valor' => 500]))
            ->assertCreated()
            ->assertJsonPath('descuento_monto', '200.00')
            ->assertJsonPath('total', '0.00');
    }

    public function test_recibir_ingresa_el_lote_con_el_costo_real(): void
    {
        $id = $this->comoAdmin()->postJson('/api/compras', $this->datos(['descuento_tipo' => 'monto', 'descuento_valor' => 20, 'flete' => 10]))
            ->assertCreated()->json('id');

        $this->comoAdmin()->postJson("/api/compras/{$id}/recibir")->assertOk();

        /* (200 − 20 + 10) / 20 unidades */
        $this->assertEqualsWithDelta(9.5, (float) Lote::where('codigo_lote', 'L1')->value('costo_unitario'), 0.0001);
    }

    public function test_validaciones_de_cabecera(): void
    {
        $this->comoAdmin()->postJson('/api/compras', $this->datos(['tipo_documento' => 'ticket']))->assertStatus(422);
        $this->comoAdmin()->postJson('/api/compras', $this->datos(['fecha_ingreso' => '2026-12-01']))->assertStatus(422);
        $this->comoAdmin()->postJson('/api/compras', $this->datos(['percepcion_pct' => 11]))->assertStatus(422);
    }
}
