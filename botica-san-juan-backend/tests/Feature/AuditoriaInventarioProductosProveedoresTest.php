<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Lote;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lo que encontró la auditoría de Inventario, Productos y Proveedores:
 *  - el ajuste de Inventario reescribía productos.stock sin tocar lotes ni
 *    dejar movimiento;
 *  - un producto sin concentración (un tercio del catálogo) no se podía editar;
 *  - la afectación IGV no se validaba ni tenía campo;
 *  - borrar un proveedor con compras daba 500.
 */
class AuditoriaInventarioProductosProveedoresTest extends TestCase
{
    use RefreshDatabase;

    private ?string $token = null;

    private function comoAdmin(): static
    {
        $this->token ??= $this->crearAdministrador()->createToken('panel')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function producto(array $extra = []): Producto
    {
        return Producto::create($extra + [
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '', 'laboratorio' => 'Lab',
            'presentacion' => 'Unidad', 'tipo' => 'TOCADOR', 'categoria' => 'General',
            'precio' => 4.50, 'stock' => 0,
        ]);
    }

    private function lote(Producto $p, string $codigo, int $cantidad, string $vence): Lote
    {
        $lote = Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => $codigo, 'cantidad_inicial' => $cantidad,
            'cantidad_actual' => $cantidad, 'fecha_vencimiento' => $vence, 'estado' => 'activo',
        ]);
        $p->increment('stock', $cantidad);

        return $lote;
    }

    // ------------------------------------------------------------- inventario

    public function test_descontar_desde_inventario_sale_por_fefo_y_deja_movimiento_por_lote(): void
    {
        $p = $this->producto();
        $pronto = $this->lote($p, 'PRONTO', 3, now()->addMonths(2)->toDateString());
        $tarde = $this->lote($p, 'TARDE', 10, now()->addYear()->toDateString());

        $this->comoAdmin()->postJson("/api/inventario/productos/{$p->id}/ajustar", [
            'diferencia' => -5, 'motivo' => 'Conteo físico',
        ])->assertOk()->assertJsonPath('data.stock', 8)->assertJsonCount(2, 'data.lotes');

        $this->assertSame(0, $pronto->fresh()->cantidad_actual);
        $this->assertSame(8, $tarde->fresh()->cantidad_actual);
        $this->assertSame(8, (int) $p->fresh()->stock);
        $this->assertSame((int) $p->fresh()->stock, (int) Lote::where('producto_id', $p->id)->sum('cantidad_actual'));
        $this->assertSame(2, MovimientoStock::where('producto_id', $p->id)->where('tipo', 'ajuste')->where('motivo', 'Conteo físico')->count());
    }

    public function test_sumar_entra_al_lote_que_vence_mas_tarde(): void
    {
        $p = $this->producto();
        $this->lote($p, 'PRONTO', 3, now()->addMonths(2)->toDateString());
        $tarde = $this->lote($p, 'TARDE', 10, now()->addYear()->toDateString());

        $this->comoAdmin()->postJson("/api/inventario/productos/{$p->id}/ajustar", [
            'diferencia' => 4, 'motivo' => 'Devolución de cliente',
        ])->assertOk()->assertJsonPath('data.stock', 17);

        $this->assertSame(14, $tarde->fresh()->cantidad_actual);
    }

    public function test_el_ajuste_exige_motivo_y_no_descuenta_mas_de_lo_que_hay(): void
    {
        $p = $this->producto();
        $this->lote($p, 'L1', 2, now()->addYear()->toDateString());

        $this->comoAdmin()->postJson("/api/inventario/productos/{$p->id}/ajustar", ['diferencia' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->comoAdmin()->postJson("/api/inventario/productos/{$p->id}/ajustar", ['diferencia' => -3, 'motivo' => 'Producto dañado'])
            ->assertUnprocessable();
        $this->assertSame(2, (int) $p->fresh()->stock);
    }

    public function test_un_producto_sin_lotes_no_se_ajusta_sin_registrar_su_lote(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->postJson("/api/inventario/productos/{$p->id}/ajustar", ['diferencia' => 5, 'motivo' => 'Ingreso sin lote'])
            ->assertUnprocessable();
    }

    public function test_el_put_del_producto_ya_no_cambia_el_stock_de_un_producto_con_lotes(): void
    {
        $p = $this->producto();
        $this->lote($p, 'L1', 5, now()->addYear()->toDateString());

        $this->comoAdmin()->putJson("/api/productos/{$p->id}", ['stock' => 50])
            ->assertUnprocessable()->assertJsonValidationErrors('stock');
        // Reenviar el mismo valor, como hace el formulario de edición, sí vale.
        $this->comoAdmin()->putJson("/api/productos/{$p->id}", ['stock' => 5, 'precio' => 5.00])->assertOk();
        $this->assertSame(5, (int) $p->fresh()->stock);
    }

    // -------------------------------------------------------------- productos

    public function test_un_producto_sin_concentracion_se_crea_y_se_edita(): void
    {
        $id = $this->comoAdmin()->postJson('/api/productos', [
            'nombre' => 'JABON MONCLER', 'laboratorio' => 'MONCLER', 'presentacion' => 'Unidad',
            'tipo' => 'TOCADOR', 'stock' => 0, 'precio' => 3.50, 'codigo_barras' => '7709658360179',
        ])->assertCreated()->assertJsonPath('concentracion', '')->json('id');

        $this->comoAdmin()->putJson("/api/productos/{$id}", [
            'nombre' => 'JABON MONCLER', 'concentracion' => null, 'precio' => 3.90,
        ])->assertOk()->assertJsonPath('precio', '3.90');
    }

    public function test_la_afectacion_igv_se_edita_desde_el_panel_y_se_valida(): void
    {
        $p = $this->producto();

        $this->comoAdmin()->putJson("/api/productos/{$p->id}", [
            'tipo_afectacion_igv' => '20', 'base_legal_exoneracion' => 'ley_28553',
        ])->assertOk()->assertJsonPath('tipo_afectacion_igv', '20');
        $this->assertFalse((bool) $p->fresh()->afecto_igv);

        $this->comoAdmin()->putJson("/api/productos/{$p->id}", ['tipo_afectacion_igv' => '99'])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo_afectacion_igv');
        $this->comoAdmin()->putJson("/api/productos/{$p->id}", ['afecto_igv' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('afecto_igv');

        $this->comoAdmin()->putJson("/api/productos/{$p->id}", ['tipo_afectacion_igv' => '10'])->assertOk();
        $this->assertNull($p->fresh()->base_legal_exoneracion);
        $this->assertTrue((bool) $p->fresh()->afecto_igv);
    }

    public function test_el_codigo_de_barras_no_se_repite(): void
    {
        $this->producto(['codigo_barras' => '7750000000017']);
        $otro = $this->producto();

        $this->comoAdmin()->putJson("/api/productos/{$otro->id}", ['codigo_barras' => '7750000000017'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo_barras');
    }

    // ------------------------------------------------------------ proveedores

    public function test_proveedor_se_lista_crea_edita_y_se_vincula_a_una_compra(): void
    {
        $id = $this->comoAdmin()->postJson('/api/proveedores', [
            'nombre' => '  Droguería Lima ', 'ruc' => '20123456789', 'dias_credito' => 30,
        ])->assertCreated()->assertJsonPath('nombre', 'Droguería Lima')->json('id');

        $this->comoAdmin()->putJson("/api/proveedores/{$id}", ['telefono' => '014445566'])
            ->assertOk()->assertJsonPath('telefono', '014445566');
        $this->comoAdmin()->postJson('/api/proveedores', ['nombre' => 'Otra', 'ruc' => '20123456789'])
            ->assertUnprocessable()->assertJsonValidationErrors('ruc');

        $this->comoAdmin()->postJson('/api/compras', [
            'proveedor_id' => $id, 'numero_compra' => 'F001-123', 'fecha_compra' => now()->toDateString(), 'total' => 250,
        ])->assertCreated()->assertJsonPath('proveedor.nombre', 'Droguería Lima');

        $this->comoAdmin()->getJson("/api/compras?proveedor_id={$id}")->assertOk();
        $this->comoAdmin()->getJson("/api/proveedores/{$id}")->assertOk()->assertJsonPath('compras_count', 1);
        $this->comoAdmin()->getJson('/api/proveedores?q=Lima')->assertOk()->assertJsonPath('0.id', $id);
    }

    public function test_borrar_un_proveedor_con_compras_responde_409_y_sin_compras_lo_borra(): void
    {
        $con = Proveedor::create(['nombre' => 'Con compras', 'activo' => true]);
        Compra::create(['proveedor_id' => $con->id, 'numero_compra' => 'C-1', 'fecha_compra' => now()->toDateString(), 'estado' => 'borrador', 'total' => 10]);
        $sin = Proveedor::create(['nombre' => 'Sin compras', 'activo' => true]);

        $this->comoAdmin()->deleteJson("/api/proveedores/{$con->id}")->assertStatus(409)->assertJsonPath('compras', 1);
        $this->assertNotNull($con->fresh());

        $this->comoAdmin()->deleteJson("/api/proveedores/{$sin->id}")->assertOk();
        $this->assertNull($sin->fresh());
    }
}
