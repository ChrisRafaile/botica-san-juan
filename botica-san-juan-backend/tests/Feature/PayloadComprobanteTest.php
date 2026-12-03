<?php

namespace Tests\Feature;

use App\Models\ComprobanteElectronico;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Producto;
use App\Services\Sunat\PayloadComprobante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El payload que viaja al microservicio lleva una línea por producto, con el
 * valor unitario SIN IGV y la afectación congelada de la línea.
 */
class PayloadComprobanteTest extends TestCase
{
    use RefreshDatabase;

    public function test_arma_lineas_con_valor_sin_igv_y_afectacion_congelada(): void
    {
        $cliente = $this->crearCliente();

        $gravado = $this->producto('PARACETAMOL', '500 mg', '10', '7750001');
        // Producto marcado gravado HOY, pero la línea se emitió exonerada:
        // debe ganar la foto de la línea, no la del producto.
        $exonerado = $this->producto('INSULINA', '100 UI', '10', '7750002');

        $pedido = Pedido::create([
            'usuario_id' => $cliente->id,
            'fecha_pedido' => now(),
            'total' => 31.60,
            'estado' => 'confirmado',
        ]);

        // Gravado: precio con IGV 11.80 -> valor sin IGV 10.00
        $this->linea($pedido, $gravado, cantidad: 2, precio: 11.80, afectacion: '10');
        // Exonerado (por la línea): precio 8.00 va tal cual
        $this->linea($pedido, $exonerado, cantidad: 1, precio: 8.00, afectacion: '20');

        $comprobante = ComprobanteElectronico::create([
            'pedido_id' => $pedido->id,
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'numero' => 5,
            'cliente_nombre' => $cliente->nombre,
            'cliente_documento' => $cliente->dni,
            'total' => 31.60,
            'estado_sunat' => 'pendiente',
            'fecha_emision' => now(),
        ]);

        $payload = app(PayloadComprobante::class)->desde($comprobante);

        $this->assertSame('boleta', $payload['tipo_comprobante']);
        $this->assertSame('B001', $payload['serie']);
        $this->assertCount(2, $payload['lineas']);

        [$l1, $l2] = $payload['lineas'];

        // Línea gravada: valor sin IGV exacto.
        $this->assertSame('10', $l1['afectacion']);
        $this->assertEqualsWithDelta(10.00, $l1['valor_unitario'], 0.0001);
        $this->assertSame(2, $l1['cantidad']);
        $this->assertStringContainsString('PARACETAMOL', $l1['descripcion']);
        $this->assertSame('7750001', $l1['codigo']);

        // Línea exonerada: gana la afectación de la LÍNEA (20), precio tal cual.
        $this->assertSame('20', $l2['afectacion']);
        $this->assertEqualsWithDelta(8.00, $l2['valor_unitario'], 0.0001);
    }

    public function test_sin_detalles_las_lineas_van_vacias(): void
    {
        $cliente = $this->crearCliente();

        $pedido = Pedido::create([
            'usuario_id' => $cliente->id,
            'fecha_pedido' => now(),
            'total' => 50.00,
            'estado' => 'confirmado',
        ]);

        $comprobante = ComprobanteElectronico::create([
            'pedido_id' => $pedido->id,
            'tipo_comprobante' => 'boleta',
            'serie' => 'B001',
            'numero' => 6,
            'cliente_nombre' => $cliente->nombre,
            'cliente_documento' => $cliente->dni,
            'total' => 50.00,
            'estado_sunat' => 'pendiente',
            'fecha_emision' => now(),
        ]);

        $payload = app(PayloadComprobante::class)->desde($comprobante);

        $this->assertSame([], $payload['lineas']);
        $this->assertSame(50.00, $payload['total']);
    }

    private function producto(string $nombre, string $concentracion, string $afectacion, string $codigoBarras): Producto
    {
        return Producto::create([
            'nombre' => $nombre,
            'concentracion' => $concentracion,
            'laboratorio' => 'Lab',
            'presentacion' => 'Caja',
            'tipo' => 'medicamento',
            'categoria' => 'General',
            'precio' => 10,
            'stock' => 100,
            'codigo_barras' => $codigoBarras,
            'tipo_afectacion_igv' => $afectacion,
        ]);
    }

    private function linea(Pedido $pedido, Producto $producto, int $cantidad, float $precio, string $afectacion): void
    {
        PedidoDetalle::create([
            'pedido_id' => $pedido->id,
            'producto_id' => $producto->id,
            'unidad_venta' => 'unidad',
            'factor_unidades' => 1,
            'cantidad' => $cantidad,
            'cantidad_unidades' => $cantidad,
            'precio_unitario' => $precio,
            'precio' => $precio,
            'subtotal' => round($precio * $cantidad, 2),
            'tipo_afectacion_igv' => $afectacion,
        ]);
    }
}
