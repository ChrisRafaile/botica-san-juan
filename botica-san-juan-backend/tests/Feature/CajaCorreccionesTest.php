<?php

namespace Tests\Feature;

use App\Models\EventoOperacion;
use App\Models\Lote;
use App\Models\Notificacion;
use App\Models\Producto;
use App\Models\SesionCaja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Correcciones de caja: editar el monto inicial de una caja abierta y anular
 * una apertura errónea sin ventas ni movimientos.
 */
class CajaCorreccionesTest extends TestCase
{
    use RefreshDatabase;

    private function abrir(float $monto = 100): int
    {
        return (int) $this->postJson('/api/caja/abrir', ['monto_inicial' => $monto])
            ->assertCreated()
            ->json('sesion.id');
    }

    // ------------------------------------------------------- monto inicial

    public function test_solo_administracion_edita_el_monto_inicial(): void
    {
        $admin = $this->crearAdministrador();
        Sanctum::actingAs($admin);
        $id = $this->abrir();

        $this->app['auth']->forgetGuards();
        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 50, 'motivo' => 'Error de tipeo'])
            ->assertUnauthorized();

        Sanctum::actingAs($this->crearCliente());
        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 50, 'motivo' => 'Error de tipeo'])
            ->assertForbidden();
    }

    public function test_valida_monto_y_motivo(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $id = $this->abrir();

        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => -1, 'motivo' => 'Error de tipeo'])
            ->assertUnprocessable()->assertJsonValidationErrors('monto_inicial');
        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 50, 'motivo' => 'mal'])
            ->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 50])
            ->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 50, 'motivo' => str_repeat('x', 256)])
            ->assertUnprocessable()->assertJsonValidationErrors('motivo');
    }

    public function test_edita_recalcula_el_esperado_y_deja_rastro_en_bitacora(): void
    {
        $admin = $this->crearAdministrador();
        Sanctum::actingAs($admin);
        $id = $this->abrir(100);

        $this->postJson('/api/caja/movimientos', ['tipo' => 'ingreso', 'monto' => 20, 'motivo' => 'Sencillo'])
            ->assertCreated();

        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 150, 'motivo' => 'Se contó mal el fondo'])
            ->assertOk()
            ->assertJsonPath('sesion.id', $id)
            ->assertJsonPath('sesion.estado', 'abierta')
            ->assertJsonPath('sesion.monto_inicial', 150)
            ->assertJsonPath('sesion.total_ingresos', 20)
            ->assertJsonStructure(['sesion' => ['id', 'usuario_id', 'cajero', 'estado', 'monto_inicial', 'ventas_efectivo',
                'total_ingresos', 'total_egresos', 'monto_esperado', 'monto_contado', 'diferencia', 'abierta_en', 'movimientos']]);

        $this->getJson('/api/caja/actual')
            ->assertJsonPath('arqueo.monto_inicial', 150)
            ->assertJsonPath('arqueo.monto_esperado', 170);

        $evento = EventoOperacion::where('codigo', EventoOperacion::CAJA_MONTO_INICIAL_EDITADO)->first();
        $this->assertNotNull($evento);
        $this->assertSame($admin->id, $evento->usuario_id);
        $this->assertEquals(100, $evento->contexto['anterior']);
        $this->assertEquals(150, $evento->contexto['nuevo']);
        $this->assertSame('Se contó mal el fondo', $evento->contexto['motivo']);

        $aviso = Notificacion::where('tipo', 'caja_monto_inicial')->first();
        $this->assertNotNull($aviso);
        $this->assertSame($admin->id, $aviso->usuario_id);

        // Al cerrar, la diferencia se calcula contra el esperado corregido.
        $this->postJson("/api/caja/{$id}/cerrar", ['monto_contado' => 170])
            ->assertOk()
            ->assertJsonPath('sesion.diferencia', 0);
    }

    public function test_no_se_edita_una_caja_cerrada(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $id = $this->abrir();
        $this->postJson("/api/caja/{$id}/cerrar", ['monto_contado' => 100])->assertOk();

        $this->patchJson("/api/caja/{$id}/monto-inicial", ['monto_inicial' => 50, 'motivo' => 'Error de tipeo'])
            ->assertStatus(422)
            ->assertJsonStructure(['message']);

        $this->assertEquals(100, SesionCaja::find($id)->monto_inicial);
    }

    // ------------------------------------------------------------ anulación

    public function test_anula_una_apertura_vacia_y_se_puede_reabrir(): void
    {
        $admin = $this->crearAdministrador();
        Sanctum::actingAs($admin);
        $id = $this->abrir(80);

        $this->deleteJson("/api/caja/{$id}")->assertOk()->assertExactJson(['ok' => true]);

        $sesion = SesionCaja::find($id);
        $this->assertNotNull($sesion, 'Anular no borra la fila.');
        $this->assertSame('anulada', $sesion->estado);
        $this->assertNotNull($sesion->anulada_en);
        $this->assertSame($admin->id, $sesion->anulada_por);

        $this->getJson('/api/caja/actual')->assertExactJson(['sesion' => null, 'arqueo' => null]);

        $this->assertNotNull(EventoOperacion::where('codigo', EventoOperacion::CAJA_APERTURA_ANULADA)->first());

        $nueva = $this->abrir(100);
        $this->assertNotSame($id, $nueva);

        // El historial la sigue listando, pero no la cuenta como turno.
        $historial = $this->getJson('/api/caja/historial')->assertOk();
        $this->assertSame(1, $historial->json('kpis.total_sesiones'));
        $this->assertContains('anulada', collect($historial->json('sesiones'))->pluck('estado')->all());
    }

    public function test_no_se_anula_con_movimientos(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $id = $this->abrir();
        $this->postJson('/api/caja/movimientos', ['tipo' => 'egreso', 'monto' => 5, 'motivo' => 'Compra de bolsas'])
            ->assertCreated();

        $this->deleteJson("/api/caja/{$id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'movimiento'));

        $this->assertSame('abierta', SesionCaja::find($id)->estado);
    }

    public function test_no_se_anula_con_ventas(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $id = $this->abrir();

        $producto = Producto::create([
            'nombre' => 'Ibuprofeno 400 mg',
            'concentracion' => '400 mg',
            'presentacion' => 'Tableta',
            'laboratorio' => 'Lab',
            'tipo' => 'Generico',
            'stock' => 10,
            'precio' => 5,
            'afecto_igv' => true,
            'tipo_afectacion_igv' => 'gravado',
        ]);
        Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'IBU-01',
            'fecha_vencimiento' => now()->addMonths(6),
            'cantidad_inicial' => 10,
            'cantidad_actual' => 10,
            'estado' => 'activo',
        ]);

        // Venta con Yape: no deja movimiento de caja, pero sí es del turno.
        $this->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'monto' => 5]],
        ])->assertCreated();

        $this->deleteJson("/api/caja/{$id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'venta'));
    }

    public function test_no_se_anula_una_caja_cerrada_ni_se_cierra_una_anulada(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $id = $this->abrir();
        $this->postJson("/api/caja/{$id}/cerrar", ['monto_contado' => 100])->assertOk();
        $this->deleteJson("/api/caja/{$id}")->assertStatus(422);

        $otra = $this->abrir();
        $this->deleteJson("/api/caja/{$otra}")->assertOk();
        $this->postJson("/api/caja/{$otra}/cerrar", ['monto_contado' => 100])->assertStatus(409);
    }

    public function test_el_resumen_de_una_apertura_anulada_no_incluye_ventas_posteriores(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $anulada = $this->abrir();
        $this->deleteJson("/api/caja/{$anulada}")->assertOk();

        $this->travel(5)->minutes();
        $this->abrir();

        $producto = Producto::create([
            'nombre' => 'Paracetamol 500 mg',
            'concentracion' => '500 mg',
            'presentacion' => 'Tableta',
            'laboratorio' => 'Lab',
            'tipo' => 'Generico',
            'stock' => 10,
            'precio' => 2,
            'afecto_igv' => true,
            'tipo_afectacion_igv' => 'gravado',
        ]);
        Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'PAR-01',
            'fecha_vencimiento' => now()->addMonths(6),
            'cantidad_inicial' => 10,
            'cantidad_actual' => 10,
            'estado' => 'activo',
        ]);
        $this->postJson('/api/pos/ventas', [
            'items' => [['producto_id' => $producto->id, 'unidad_venta' => 'unidad', 'cantidad' => 1]],
            'pagos' => [['medio' => 'yape', 'monto' => 2]],
        ])->assertCreated();

        // La venta es del turno nuevo; el ticket de la anulada termina al anularse.
        $this->getJson("/api/caja/{$anulada}/cierre")
            ->assertOk()
            ->assertJsonPath('ventas.cantidad', 0);
    }

    public function test_un_cliente_no_puede_anular(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $id = $this->abrir();

        Sanctum::actingAs($this->crearCliente());
        $this->deleteJson("/api/caja/{$id}")->assertForbidden();
        $this->assertSame('abierta', SesionCaja::find($id)->estado);
    }
}
