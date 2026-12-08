<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlertasVencimientoFiltrosTest extends TestCase
{
    use RefreshDatabase;

    private function tokenAdmin(): string
    {
        return $this->crearAdministrador()->createToken('admin')->plainTextToken;
    }

    private function crearProducto(string $nombre, string $codigoBarras, ?string $codigoDigemid = null): Producto
    {
        return Producto::create([
            'nombre' => $nombre,
            'concentracion' => '500MG',
            'laboratorio' => 'MEDIFARMA',
            'presentacion' => 'Caja x 20',
            'tipo' => 'TABLETA',
            'codigo_barras' => $codigoBarras,
            'codigo_digemid' => $codigoDigemid,
            'stock' => 20,
            'precio' => 12.00,
        ]);
    }

    public function test_filtra_por_nombre_codigo_barras_y_numero_de_lote(): void
    {
        $token = $this->tokenAdmin();

        $p1 = $this->crearProducto('Ácido Fólico 5mg', '7751111111111', 'DIG-001');
        $p2 = $this->crearProducto('Paracetamol 500mg', '7752222222222', 'DIG-002');

        Lote::create([
            'producto_id' => $p1->id,
            'codigo_lote' => 'LOT-ACIDO-99',
            'fecha_vencimiento' => now()->addDays(20)->toDateString(),
            'cantidad_inicial' => 10,
            'cantidad_actual' => 10,
            'costo_unitario' => 2.50,
            'estado' => 'activo',
        ]);

        Lote::create([
            'producto_id' => $p2->id,
            'codigo_lote' => 'LOT-PARA-44',
            'fecha_vencimiento' => now()->addDays(50)->toDateString(),
            'cantidad_inicial' => 15,
            'cantidad_actual' => 15,
            'costo_unitario' => 1.50,
            'estado' => 'activo',
        ]);

        // Busqueda sin tildes por nombre
        $porNombre = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/inventario/vencimientos?q=acido+folico');
        $porNombre->assertSuccessful();
        $this->assertCount(1, $porNombre->json('lotes'));
        $this->assertSame('LOT-ACIDO-99', $porNombre->json('lotes.0.codigo_lote'));
        $this->assertSame('7751111111111', $porNombre->json('lotes.0.producto.codigo_barras'));

        // Busqueda por codigo de barras
        $porCodigo = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/inventario/vencimientos?q=7752222222222');
        $porCodigo->assertSuccessful();
        $this->assertCount(1, $porCodigo->json('lotes'));
        $this->assertSame('LOT-PARA-44', $porCodigo->json('lotes.0.codigo_lote'));

        // Busqueda por numero de lote
        $porLote = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/inventario/vencimientos?q=PARA-44');
        $porLote->assertSuccessful();
        $this->assertCount(1, $porLote->json('lotes'));
        $this->assertSame($p2->id, $porLote->json('lotes.0.producto_id'));
    }

    public function test_soporta_paginacion_conservando_resumen_global(): void
    {
        $token = $this->tokenAdmin();
        $producto = $this->crearProducto('Ibuprofeno 400mg', '7753333333333');

        for ($i = 1; $i <= 15; $i++) {
            Lote::create([
                'producto_id' => $producto->id,
                'codigo_lote' => sprintf('LOT-%03d', $i),
                'fecha_vencimiento' => now()->addDays(10 + $i)->toDateString(),
                'cantidad_inicial' => 5,
                'cantidad_actual' => 5,
                'costo_unitario' => 3.00,
                'estado' => 'activo',
            ]);
        }

        $pagina2 = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/inventario/vencimientos?page=2&per_page=10');

        $pagina2->assertSuccessful();
        $this->assertCount(5, $pagina2->json('lotes'));
        $this->assertSame(15, $pagina2->json('resumen.total'));
        $this->assertSame(2, $pagina2->json('paginacion.current_page'));
        $this->assertSame(2, $pagina2->json('paginacion.last_page'));
        $this->assertSame(10, $pagina2->json('paginacion.per_page'));
        $this->assertSame(15, $pagina2->json('paginacion.total'));
        $this->assertSame(11, $pagina2->json('paginacion.from'));
        $this->assertSame(15, $pagina2->json('paginacion.to'));
    }
}
