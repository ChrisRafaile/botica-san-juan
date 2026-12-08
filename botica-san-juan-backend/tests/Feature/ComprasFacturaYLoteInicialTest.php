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
 * v1.0.6: compras registradas como la factura del proveedor (cajas × factor,
 * lote, vencimiento, IGV, precio de venta) y lote inicial al crear productos.
 */
class ComprasFacturaYLoteInicialTest extends TestCase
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
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '500 mg', 'laboratorio' => 'Lab',
            'presentacion' => 'Caja', 'tipo' => 'CAJA', 'categoria' => 'General', 'precio' => 2.00, 'stock' => 0,
        ]);
    }

    private function proveedor(string $nombre = 'Droguería Lima'): Proveedor
    {
        return Proveedor::create(['nombre' => $nombre, 'activo' => true]);
    }

    private function factura(Proveedor $prov, array $items, array $extra = []): array
    {
        return $extra + [
            'proveedor_id' => $prov->id,
            'numero_factura' => 'F002-00018744',
            'guia_remision' => 'T002-00020763',
            'fecha_compra' => '2026-12-05',
            'fecha_vencimiento_pago' => '2027-01-04',
            'condicion_pago' => 'credito',
            'precios_incluyen_igv' => true,
            'items' => $items,
        ];
    }

    private function assertStockCuadra(Producto $p): void
    {
        $this->assertSame(
            (int) $p->fresh()->stock,
            (int) Lote::where('producto_id', $p->id)->sum('cantidad_actual'),
            'El stock del producto debe ser la suma de sus lotes.',
        );
    }

    // ------------------------------------------------------- lote inicial

    public function test_crear_producto_con_stock_crea_su_lote_inicial_con_vencimiento_y_costo(): void
    {
        $id = $this->comoAdmin()->postJson('/api/productos', [
            'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'laboratorio' => 'Genfar',
            'presentacion' => 'Caja', 'tipo' => 'CAJA', 'stock' => 28, 'precio' => 0.80,
            'lote_inicial_codigo' => 'me25j022', 'lote_inicial_vencimiento' => '2027-10-31', 'lote_inicial_costo' => 0.35,
        ])->assertCreated()->assertJsonPath('stock', 28)->json('id');

        $lote = Lote::where('producto_id', $id)->sole();
        $this->assertSame('ME25J022', $lote->codigo_lote);
        $this->assertSame('2027-10-31', $lote->fecha_vencimiento->toDateString());
        $this->assertSame(28, $lote->cantidad_actual);
        $this->assertEqualsWithDelta(0.35, (float) $lote->costo_unitario, 0.0001);
        $this->assertSame(1, MovimientoStock::where('producto_id', $id)->where('referencia_tipo', 'alta_producto')->count());
        $this->assertStockCuadra(Producto::find($id));
    }

    public function test_sin_numero_de_lote_se_usa_lote_inicial_y_sin_stock_no_se_crea_lote(): void
    {
        $con = $this->comoAdmin()->postJson('/api/productos', [
            'nombre' => 'JABON', 'laboratorio' => 'X', 'presentacion' => 'Unidad', 'tipo' => 'UNIDAD',
            'stock' => 5, 'precio' => 3,
        ])->assertCreated()->json('id');
        $this->assertSame('LOTE-INICIAL', Lote::where('producto_id', $con)->value('codigo_lote'));

        $sin = $this->comoAdmin()->postJson('/api/productos', [
            'nombre' => 'CREMA', 'laboratorio' => 'X', 'presentacion' => 'Unidad', 'tipo' => 'UNIDAD',
            'stock' => 0, 'precio' => 3, 'lote_inicial_codigo' => 'L1',
        ])->assertCreated()->json('id');
        $this->assertSame(0, Lote::where('producto_id', $sin)->count());
    }

    public function test_acepta_los_nombres_alternativos_del_lote_inicial(): void
    {
        $id = $this->comoAdmin()->postJson('/api/productos', [
            'nombre' => 'GASA', 'laboratorio' => 'X', 'presentacion' => 'Unidad', 'tipo' => 'UNIDAD',
            'stock' => 12, 'precio' => 1,
            'lote_numero' => 'g-01', 'fecha_vencimiento' => '2028-02-29', 'costo_unitario' => 0.4,
        ])->assertCreated()->json('id');

        $lote = Lote::where('producto_id', $id)->sole();
        $this->assertSame(['G-01', '2028-02-29', 12], [$lote->codigo_lote, $lote->fecha_vencimiento->toDateString(), $lote->cantidad_actual]);
        $this->assertEqualsWithDelta(0.4, (float) $lote->costo_unitario, 0.0001);

        // Si vienen los dos, mandan los del formulario.
        $otro = $this->comoAdmin()->postJson('/api/productos', [
            'nombre' => 'GASA 2', 'laboratorio' => 'X', 'presentacion' => 'Unidad', 'tipo' => 'UNIDAD',
            'stock' => 3, 'precio' => 1, 'lote_inicial_codigo' => 'FORM', 'lote_numero' => 'ALIAS',
        ])->assertCreated()->json('id');
        $this->assertSame('FORM', Lote::where('producto_id', $otro)->value('codigo_lote'));
    }

    // ------------------------------------------------------------ listado

    public function test_el_listado_pagina_y_filtra_por_proveedor_estado_fechas_y_documento(): void
    {
        $a = $this->proveedor('Droguería Alfa');
        $b = $this->proveedor('Distribuidora Beta');
        foreach (range(1, 30) as $i) {
            Compra::create([
                'proveedor_id' => $i % 2 ? $a->id : $b->id, 'numero_compra' => 'SYSV-'.$i,
                'fecha_compra' => '2026-11-'.str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT),
                'estado' => 'recibida', 'total' => 10, 'observaciones' => "Importada de SYSVGES. Documento 19 {$i}-00000000.",
            ]);
        }
        Compra::create(['proveedor_id' => $a->id, 'numero_compra' => 'OC-000001', 'numero_factura' => 'F002-00018744',
            'guia_remision' => 'T002-00020763', 'fecha_compra' => '2026-12-05', 'estado' => 'borrador', 'total' => 0]);

        $this->comoAdmin()->getJson('/api/compras?page=1&per_page=25')
            ->assertOk()->assertJsonPath('total', 31)->assertJsonPath('per_page', 25)->assertJsonCount(25, 'data')
            ->assertJsonPath('data.0.numero_compra', 'OC-000001');
        $this->comoAdmin()->getJson('/api/compras?page=2&per_page=25')->assertJsonCount(6, 'data');

        $this->comoAdmin()->getJson("/api/compras?per_page=50&proveedor_id={$b->id}")->assertJsonPath('total', 15);
        $this->comoAdmin()->getJson('/api/compras?per_page=50&estado=borrador')->assertJsonPath('total', 1);
        $this->comoAdmin()->getJson('/api/compras?per_page=50&desde=2026-11-01&hasta=2026-11-05')->assertJsonPath('total', 7); // días 1-5: i = 1..4 y 28..30
        $this->comoAdmin()->getJson('/api/compras?per_page=50&q=f002-00018744')->assertJsonPath('data.0.numero_compra', 'OC-000001');
        $this->comoAdmin()->getJson('/api/compras?per_page=50&q=T002-00020763')->assertJsonPath('total', 1);
        $this->comoAdmin()->getJson('/api/compras?per_page=50&q=19 7-00000000')->assertJsonPath('data.0.numero_compra', 'SYSV-7');
        $this->comoAdmin()->getJson('/api/compras?per_page=50&estado=pendiente')->assertUnprocessable();
    }

    // ----------------------------------------------------- factura y cálculo

    public function test_borrador_calcula_cajas_por_factor_igv_descuento_y_no_mueve_stock(): void
    {
        $prov = $this->proveedor();
        $gravado = $this->producto();
        $exonerado = $this->producto(['tipo_afectacion_igv' => '20']);

        $r = $this->comoAdmin()->postJson('/api/compras', $this->factura($prov, [
            ['producto_id' => $gravado->id, 'cantidad' => 2, 'factor' => 28, 'codigo_lote' => 'ME25J022',
                'fecha_vencimiento' => '2027-10-31', 'costo_unitario' => 50, 'descuento_pct' => 10],
            ['producto_id' => $exonerado->id, 'cantidad' => 1, 'costo_unitario' => 20],
        ], ['precios_incluyen_igv' => false]))->assertCreated();

        $r->assertJsonPath('estado', 'borrador')
            ->assertJsonPath('numero_compra', 'OC-000001')
            ->assertJsonPath('detalles.0.unidades', 56)
            ->assertJsonPath('detalles.0.valor', '90.00')     // 2 × 50 − 10 %
            ->assertJsonPath('detalles.0.igv', '16.20')       // sin IGV → se agrega 18 %
            ->assertJsonPath('detalles.0.importe', '106.20')
            ->assertJsonPath('detalles.0.costo_unitario_base', '1.8964') // 106.20 / 56
            ->assertJsonPath('detalles.1.igv', '0.00')        // exonerado: sin IGV
            ->assertJsonPath('subtotal', '110.00')
            ->assertJsonPath('igv', '16.20')
            ->assertJsonPath('total', '126.20');

        $this->assertSame(0, Lote::count(), 'Un borrador no toca el inventario.');
    }

    public function test_con_igv_el_importe_es_lo_digitado_y_se_separa_la_base(): void
    {
        $p = $this->producto();
        $this->comoAdmin()->postJson('/api/compras', $this->factura($this->proveedor(), [
            ['producto_id' => $p->id, 'cantidad' => 1, 'factor' => 1, 'costo_unitario' => 118],
        ]))->assertCreated()
            ->assertJsonPath('detalles.0.importe', '118.00')
            ->assertJsonPath('detalles.0.valor', '100.00')
            ->assertJsonPath('detalles.0.igv', '18.00');
    }

    // ------------------------------------------------------------ recepción

    public function test_recibir_ingresa_unidades_al_lote_con_vencimiento_kardex_y_actualiza_el_precio(): void
    {
        $p = $this->producto(['precio' => 2.00]);
        $id = $this->comoAdmin()->postJson('/api/compras', $this->factura($this->proveedor(), [
            ['producto_id' => $p->id, 'cantidad' => 1, 'factor' => 28, 'codigo_lote' => 'ME25J022',
                'fecha_vencimiento' => '2027-10-31', 'costo_unitario' => 42, 'precio_venta' => 2.50],
        ]))->json('id');

        $this->comoAdmin()->postJson("/api/compras/{$id}/recibir")
            ->assertOk()->assertJsonPath('estado', 'recibida');

        $lote = Lote::where('producto_id', $p->id)->sole();
        $this->assertSame('ME25J022', $lote->codigo_lote);
        $this->assertSame(28, $lote->cantidad_actual);
        $this->assertSame('2027-10-31', $lote->fecha_vencimiento->toDateString());
        $this->assertSame($id, $lote->compra_id);
        $this->assertEqualsWithDelta(1.5, (float) $lote->costo_unitario, 0.0001); // 42 / 28
        $this->assertSame(28, (int) $p->fresh()->stock);
        $this->assertSame('2.50', (string) $p->fresh()->precio);

        $mov = MovimientoStock::where('lote_id', $lote->id)->sole();
        $this->assertSame('compra', $mov->tipo);
        $this->assertSame(28, $mov->cantidad);
        $this->assertSame('compra', $mov->referencia_tipo);
        $this->assertSame($id, $mov->referencia_id);
        $this->assertStringContainsString('F002-00018744', $mov->motivo);

        // Recibir otra vez no duplica el stock.
        $this->comoAdmin()->postJson("/api/compras/{$id}/recibir")->assertUnprocessable();
        $this->assertSame(28, (int) $p->fresh()->stock);
        $this->assertStockCuadra($p);
    }

    public function test_guardar_directo_como_recibida_y_sumar_al_lote_existente_del_mismo_codigo(): void
    {
        $p = $this->producto();
        Lote::create(['producto_id' => $p->id, 'codigo_lote' => 'ME25J022', 'cantidad_inicial' => 10,
            'cantidad_actual' => 10, 'fecha_vencimiento' => '2027-10-31', 'estado' => 'activo']);
        $p->update(['stock' => 10]);

        $this->comoAdmin()->postJson('/api/compras', $this->factura($this->proveedor(), [
            ['producto_id' => $p->id, 'cantidad' => 3, 'factor' => 10, 'codigo_lote' => 'me25j022',
                'fecha_vencimiento' => '2027-10-31', 'costo_unitario' => 9],
        ], ['estado' => 'recibida']))->assertCreated()->assertJsonPath('estado', 'recibida');

        $this->assertSame(1, Lote::where('producto_id', $p->id)->count());
        $this->assertSame(40, Lote::where('producto_id', $p->id)->value('cantidad_actual'));
        $this->assertStockCuadra($p);
    }

    public function test_solo_se_edita_un_borrador_y_lo_recibido_no_se_borra(): void
    {
        $p = $this->producto();
        $prov = $this->proveedor();
        $id = $this->comoAdmin()->postJson('/api/compras', $this->factura($prov, [
            ['producto_id' => $p->id, 'cantidad' => 1, 'costo_unitario' => 10],
        ]))->json('id');

        $this->comoAdmin()->putJson("/api/compras/{$id}", [
            'items' => [['producto_id' => $p->id, 'cantidad' => 4, 'factor' => 12, 'costo_unitario' => 10]],
        ])->assertOk()->assertJsonPath('detalles.0.unidades', 48)->assertJsonCount(1, 'detalles');

        $this->comoAdmin()->postJson("/api/compras/{$id}/recibir")->assertOk();

        $this->comoAdmin()->putJson("/api/compras/{$id}", ['observaciones' => 'cambio'])->assertUnprocessable();
        $this->comoAdmin()->deleteJson("/api/compras/{$id}")->assertStatus(409);
        $this->assertSame(48, (int) $p->fresh()->stock);

        $vacia = $this->comoAdmin()->postJson('/api/compras', $this->factura($prov, []))->json('id');
        $this->comoAdmin()->postJson("/api/compras/{$vacia}/recibir")->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->comoAdmin()->deleteJson("/api/compras/{$vacia}")->assertOk();
    }

    public function test_el_buscador_de_productos_encuentra_por_codigo_interno(): void
    {
        $p = $this->producto(['nombre' => 'JABON MONCLER']);

        $this->comoAdmin()->getJson('/api/pos/productos?q='.$p->id)
            ->assertOk()
            ->assertJsonPath('data.0.id', $p->id);
    }

    public function test_el_detalle_de_una_compra_historica_muestra_sus_lotes(): void
    {
        $p = $this->producto();
        $c = Compra::create(['proveedor_id' => $this->proveedor()->id, 'numero_compra' => 'SYSV-953',
            'fecha_compra' => '2026-10-01', 'estado' => 'recibida', 'total' => 80]);
        Lote::create(['producto_id' => $p->id, 'codigo_lote' => 'H1', 'cantidad_inicial' => 20,
            'cantidad_actual' => 12, 'fecha_vencimiento' => '2027-03-31', 'estado' => 'activo', 'compra_id' => $c->id]);

        $this->comoAdmin()->getJson("/api/compras/{$c->id}")
            ->assertOk()
            ->assertJsonPath('editable', false)
            ->assertJsonCount(0, 'detalles')
            ->assertJsonPath('lotes.0.codigo_lote', 'H1')
            ->assertJsonPath('lotes.0.cantidad_inicial', 20)
            ->assertJsonPath('lotes.0.producto.id', $p->id);
    }
}
