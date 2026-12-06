<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Subcategoria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Búsqueda exacta por código de barras para el lector USB y la cámara del POS
 * (GET /pos/productos?codigo=...).
 */
class PosBusquedaPorCodigoTest extends TestCase
{
    use RefreshDatabase;

    private function producto(string $nombre, ?string $codigo, int $stock = 0): Producto
    {
        $categoria = Categoria::firstOrCreate(['slug' => 'analgesicos'], ['nombre' => 'Analgesicos']);
        $subcategoria = Subcategoria::firstOrCreate(
            ['slug' => 'tabletas'],
            ['nombre' => 'Tabletas', 'categoria_id' => $categoria->id],
        );

        $producto = Producto::create([
            'nombre'              => $nombre,
            'concentracion'       => '500mg',
            'laboratorio'         => 'Genfar',
            'presentacion'        => 'Tableta',
            'tipo'                => 'Generico',
            'categoria_id'        => $categoria->id,
            'subcategoria_id'     => $subcategoria->id,
            'stock'               => $stock,
            'precio'              => 1.20,
            'codigo_barras'       => $codigo,
            'afecto_igv'          => true,
            'tipo_afectacion_igv' => 'gravado',
        ]);

        if ($stock > 0) {
            Lote::create([
                'producto_id'       => $producto->id,
                'codigo_lote'       => 'L-' . $producto->id,
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad_inicial'  => $stock,
                'cantidad_actual'   => $stock,
            ]);
        }

        return $producto;
    }

    public function test_devuelve_solo_la_coincidencia_exacta_del_codigo(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $buscado = $this->producto('Paracetamol 500mg', '7750182000123', 30);
        /* Su nombre contiene los dígitos: con la búsqueda por texto saldría. */
        $this->producto('Lote 7750182000123 promo', '7750182999999', 5);
        $this->producto('Paracetamol jarabe', '77501820001234');

        $respuesta = $this->getJson('/api/pos/productos?codigo=7750182000123')->assertOk();

        $this->assertSame([$buscado->id], array_column($respuesta->json('data'), 'id'));
        $this->assertSame(30, $respuesta->json('data.0.stock_disponible'));
    }

    public function test_un_codigo_no_registrado_devuelve_lista_vacia(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $this->producto('Ibuprofeno 400mg', '7750000000001', 10);

        $this->getJson('/api/pos/productos?codigo=0000000000000')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_recorta_espacios_y_admite_codigos_cortos(): void
    {
        Sanctum::actingAs($this->crearAdministrador());
        $producto = $this->producto('Alcohol 70', '7', 3);

        $this->getJson('/api/pos/productos?codigo=%207%20')
            ->assertOk()
            ->assertJsonPath('data.0.id', $producto->id);
    }
}
