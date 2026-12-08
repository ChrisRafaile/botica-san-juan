<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mostrador: P.U. editado en la caja, venta por caja con la equivalencia de
 * SYSVGES (sin blíster) e información de mostrador en la búsqueda.
 */
class PosPrecioEditadoYMostradorTest extends TestCase
{
    use RefreshDatabase;

    private ?string $token = null;

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('pos')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** MAGNESOL NARANJA tras la equivalencia: unidad S/ 1, caja de 33 a S/ 33. */
    private function magnesol(): Producto
    {
        $p = Producto::create([
            'nombre' => 'MAGNESOL NARANJA '.Str::random(4), 'concentracion' => '5G', 'laboratorio' => 'Lab',
            'presentacion' => 'Sobre', 'tipo' => 'UNIDAD', 'categoria' => 'General', 'precio' => 1.00, 'stock' => 99,
            'venta_fraccionada' => true, 'unidades_por_blister' => null, 'blisters_por_caja' => 33, 'precio_caja' => 33.00,
            'principio_activo' => 'Citrato de magnesio', 'indicaciones' => '1 sobre disuelto en agua',
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'MG-01', 'cantidad_inicial' => 99, 'cantidad_actual' => 99,
            'fecha_vencimiento' => '2028-08-31', 'estado' => 'activo',
        ]);

        return $p;
    }

    public function test_la_busqueda_trae_caja_sin_blister_lote_fefo_e_indicaciones(): void
    {
        $p = $this->magnesol();

        $r = $this->comoAdmin()->getJson('/api/pos/productos?q=MAGNESOL')->assertOk();

        $this->assertSame([['unidad', 1, 1.0], ['caja', 33, 33.0]], array_map(
            fn ($f) => [$f['unidad_venta'], $f['factor_unidades'], (float) $f['precio']],
            $r->json('data.0.formas_venta'),
        ));
        $r->assertJsonPath('data.0.lote_fefo.codigo_lote', 'MG-01')
            ->assertJsonPath('data.0.lote_fefo.fecha_vencimiento', '2028-08-31')
            ->assertJsonPath('data.0.indicaciones', '1 sobre disuelto en agua')
            ->assertJsonPath('data.0.principio_activo', 'Citrato de magnesio');
        $this->assertSame($p->id, $r->json('data.0.id'));
    }

    public function test_un_blister_de_1_no_es_otra_presentacion(): void
    {
        $p = $this->magnesol();
        $p->update(['unidades_por_blister' => 1]);

        $formas = $this->comoAdmin()->getJson('/api/pos/productos?q=MAGNESOL')->json('data.0.formas_venta');

        $this->assertSame(['unidad', 'caja'], array_column($formas, 'unidad_venta'));
    }

    public function test_el_precio_editado_en_caja_se_cobra_y_descuenta_unidades_de_la_caja(): void
    {
        Http::fake();
        $p = $this->magnesol();

        $r = $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [
                ['producto_id' => $p->id, 'unidad_venta' => 'caja', 'cantidad' => 1, 'precio_unitario' => 30.00],
                ['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 2],
            ],
            'pagos' => [['medio' => 'efectivo', 'monto_recibido' => 50]],
        ])->assertCreated();

        $this->assertEqualsWithDelta(32.00, (float) $r->json('data.total'), 0.001, 'Caja editada a S/ 30 + 2 unidades a S/ 1.');
        $this->assertSame(99 - 33 - 2, (int) $p->fresh()->stock);
    }

    public function test_un_precio_editado_invalido_se_rechaza(): void
    {
        $p = $this->magnesol();

        $this->comoAdmin()->postJson('/api/pos/ventas', [
            'tipo_comprobante' => 'nota_venta',
            'items' => [['producto_id' => $p->id, 'unidad_venta' => 'unidad', 'cantidad' => 1, 'precio_unitario' => 0]],
            'pagos' => [['medio' => 'efectivo']],
        ])->assertStatus(422);
    }
}
