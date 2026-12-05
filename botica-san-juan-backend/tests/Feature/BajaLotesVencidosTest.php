<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\MovimientoStock;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BajaLotesVencidosTest extends TestCase
{
    use RefreshDatabase;

    private function producto(int $stock): Producto
    {
        return Producto::create([
            'nombre' => 'Prod '.uniqid(), 'concentracion' => '500 mg',
            'laboratorio' => 'Lab', 'presentacion' => 'Caja', 'tipo' => 'medicamento',
            'categoria' => 'General', 'precio' => 10, 'stock' => $stock,
        ]);
    }

    private function lote(Producto $p, int $cantidad, string $vence): Lote
    {
        return Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'L-'.uniqid(),
            'cantidad_inicial' => $cantidad, 'cantidad_actual' => $cantidad,
            'fecha_vencimiento' => $vence, 'estado' => 'activo',
        ]);
    }

    public function test_sin_aplicar_no_escribe_nada(): void
    {
        $p = $this->producto(5);
        $this->lote($p, 5, now()->subMonth()->toDateString());

        $this->artisan('inventario:baja-vencidos')->assertSuccessful();

        $this->assertSame(5, (int) $p->fresh()->stock);
        $this->assertSame(0, MovimientoStock::count());
    }

    public function test_da_de_baja_solo_lo_vencido_con_asiento_auditado(): void
    {
        $admin = $this->crearAdministrador();
        $p = $this->producto(18);
        $vencidoA = $this->lote($p, 10, now()->subYear()->toDateString());
        $vencidoB = $this->lote($p, 5, now()->subDay()->toDateString());
        $vigente = $this->lote($p, 3, now()->addYear()->toDateString());

        $this->artisan('inventario:baja-vencidos', ['--usuario' => $admin->id, '--aplicar' => true])
            ->assertSuccessful();

        $this->assertSame(3, (int) $p->fresh()->stock, 'queda solo el lote vigente');
        $this->assertSame(0, (int) $vencidoA->fresh()->cantidad_actual);
        $this->assertSame(0, (int) $vencidoB->fresh()->cantidad_actual);
        $this->assertSame(3, (int) $vigente->fresh()->cantidad_actual);

        $movs = MovimientoStock::orderBy('id')->get();
        $this->assertCount(2, $movs);
        $this->assertSame([-10, -5], $movs->pluck('cantidad')->all());
        // El libro encadena: 18 → 8 → 3.
        $this->assertSame([18, 8], $movs->pluck('stock_anterior')->all());
        $this->assertSame([8, 3], $movs->pluck('stock_posterior')->all());
        $this->assertTrue($movs->every(fn ($m) => $m->tipo === 'ajuste'
            && $m->usuario_id === $admin->id
            && $m->motivo === 'Regularización inicial de lotes vencidos importados de SYSVGES'));

        // Idempotente: una segunda pasada no encuentra nada.
        $this->artisan('inventario:baja-vencidos', ['--usuario' => $admin->id, '--aplicar' => true])->assertSuccessful();
        $this->assertSame(2, MovimientoStock::count());
    }

    public function test_exige_un_administrador_para_aplicar(): void
    {
        $cliente = $this->crearCliente();
        $p = $this->producto(5);
        $this->lote($p, 5, now()->subMonth()->toDateString());

        $this->artisan('inventario:baja-vencidos', ['--usuario' => $cliente->id, '--aplicar' => true])->assertFailed();
        $this->assertSame(5, (int) $p->fresh()->stock);
    }
}
