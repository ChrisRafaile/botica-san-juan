<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\ComprobanteElectronico;
use App\Models\Lote;
use App\Models\MovimientoStock;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KardexProductoTest extends TestCase
{
    use RefreshDatabase;

    private function crearProductoBase(): Producto
    {
        return Producto::create([
            'nombre' => 'BONACOXIB 120MG CAJA X 7 UND',
            'concentracion' => '120MG',
            'laboratorio' => 'BAGO',
            'presentacion' => 'Caja x 7',
            'tipo' => 'CAJA',
            'codigo_barras' => '7750000123456',
            'stock' => 26,
            'precio' => 35.50,
        ]);
    }

    public function test_requiere_autenticacion_y_rol_administrador(): void
    {
        $producto = $this->crearProductoBase();

        $this->getJson("/api/inventario/productos/{$producto->id}/kardex")
            ->assertStatus(401);

        $cliente = $this->crearCliente();
        $tokenCliente = $cliente->createToken('cliente')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$tokenCliente}")
            ->getJson("/api/inventario/productos/{$producto->id}/kardex")
            ->assertStatus(403);
    }

    public function test_devuelve_lotes_actuales_con_estados_y_kardex_enriquecido_en_hora_lima(): void
    {
        $admin = $this->crearAdministrador(['nombre' => 'Maria Quimico']);
        $token = $admin->createToken('admin')->plainTextToken;
        $producto = $this->crearProductoBase();

        $loteVencido = Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'L-VENC-01',
            'fecha_vencimiento' => now()->subDays(10)->toDateString(),
            'cantidad_inicial' => 5,
            'cantidad_actual' => 2,
            'costo_unitario' => 18.50,
            'estado' => 'vencido',
        ]);

        $loteProximo = Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'L-PROX-02',
            'fecha_vencimiento' => now()->addDays(45)->toDateString(),
            'cantidad_inicial' => 15,
            'cantidad_actual' => 10,
            'costo_unitario' => 19.25,
            'estado' => 'activo',
        ]);

        $loteVigente = Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'L-VIG-03',
            'fecha_vencimiento' => now()->addDays(240)->toDateString(),
            'cantidad_inicial' => 20,
            'cantidad_actual' => 14,
            'costo_unitario' => 20.00,
            'estado' => 'activo',
        ]);

        Lote::create([
            'producto_id' => $producto->id,
            'codigo_lote' => 'L-AGOT-04',
            'fecha_vencimiento' => now()->addDays(300)->toDateString(),
            'cantidad_inicial' => 10,
            'cantidad_actual' => 0,
            'costo_unitario' => 20.00,
            'estado' => 'agotado',
        ]);

        $proveedor = Proveedor::create([
            'nombre' => 'Drogueria Lima SAC',
            'ruc' => '20123456789',
            'activo' => true,
        ]);

        $compra = Compra::create([
            'proveedor_id' => $proveedor->id,
            'numero_compra' => 'OC-000042',
            'numero_factura' => 'F002-000123',
            'fecha_compra' => now()->toDateString(),
            'estado' => 'recibida',
            'subtotal' => 200.00,
            'igv' => 36.00,
            'total' => 236.00,
        ]);

        $cliente = $this->crearCliente();
        $pedido = Pedido::create([
            'usuario_id' => $cliente->id,
            'total' => 71.00,
            'fecha' => now(),
        ]);

        ComprobanteElectronico::create([
            'pedido_id' => $pedido->id,
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'numero' => 12,
            'cliente_nombre' => 'Cliente de Prueba',
            'cliente_documento' => '20000002',
            'total' => 71.00,
            'estado_sunat' => 'aceptada',
            'fecha_emision' => now(),
        ]);

        MovimientoStock::create([
            'producto_id' => $producto->id,
            'lote_id' => $loteVigente->id,
            'tipo' => 'compra',
            'cantidad' => 20,
            'stock_anterior' => 10,
            'stock_posterior' => 30,
            'referencia_tipo' => 'compra',
            'referencia_id' => $compra->id,
            'usuario_id' => $admin->id,
        ]);

        MovimientoStock::create([
            'producto_id' => $producto->id,
            'lote_id' => $loteProximo->id,
            'tipo' => 'venta',
            'cantidad' => -2,
            'stock_anterior' => 30,
            'stock_posterior' => 28,
            'referencia_tipo' => 'pedido',
            'referencia_id' => $pedido->id,
            'usuario_id' => $admin->id,
        ]);

        MovimientoStock::create([
            'producto_id' => $producto->id,
            'lote_id' => $loteVencido->id,
            'tipo' => 'ajuste',
            'cantidad' => -2,
            'stock_anterior' => 28,
            'stock_posterior' => 26,
            'referencia_tipo' => 'ajuste_manual',
            'referencia_id' => null,
            'usuario_id' => $admin->id,
            'motivo' => 'Merma detectada en conteo fisico',
        ]);

        $respuesta = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/inventario/productos/{$producto->id}/kardex");

        $respuesta->assertSuccessful();

        $lotes = $respuesta->json('lotes');
        $this->assertCount(3, $lotes);
        $this->assertSame('L-VENC-01', $lotes[0]['numero_lote']);
        $this->assertSame('Vencido', $lotes[0]['estado']);
        $this->assertSame(2, $lotes[0]['stock_disponible']);
        $this->assertSame(18.5, $lotes[0]['costo_unitario']);

        $this->assertSame('L-PROX-02', $lotes[1]['numero_lote']);
        $this->assertSame('Próximo a vencer', $lotes[1]['estado']);

        $this->assertSame('L-VIG-03', $lotes[2]['numero_lote']);
        $this->assertSame('Vigente', $lotes[2]['estado']);

        $movimientos = $respuesta->json('movimientos');
        $this->assertCount(3, $movimientos);

        // Ordenados del mas reciente al mas antiguo
        $this->assertSame(-2, $movimientos[0]['cantidad']);
        $this->assertSame('Merma detectada en conteo fisico', $movimientos[0]['motivo']);
        $this->assertSame('Maria Quimico', $movimientos[0]['usuario']);
        $this->assertStringEndsWith('-05:00', $movimientos[0]['fecha_hora']);

        $this->assertSame('Boleta B001-00000012', $movimientos[1]['referencia']);
        $this->assertSame('L-PROX-02', $movimientos[1]['numero_lote']);
        $this->assertSame(-2, $movimientos[1]['cantidad']);

        $this->assertSame('Factura F002-000123', $movimientos[2]['referencia']);
        $this->assertSame('L-VIG-03', $movimientos[2]['numero_lote']);
        $this->assertSame(20, $movimientos[2]['cantidad']);

        // Con incluir_agotados=1 se devuelve tambien el lote agotado
        $conAgotados = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/inventario/productos/{$producto->id}/kardex?incluir_agotados=1");
        $conAgotados->assertSuccessful();
        $this->assertCount(4, $conAgotados->json('lotes'));
    }
}
