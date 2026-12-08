<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * legado:cargar-equivalencias: la columna `equiv` de SYSVGES (unidades por
 * caja) que el importador no trajo. Sin --aplicar solo simula.
 */
class CargarEquivalenciasSysvfarmTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = storage_path('framework/testing/equiv-'.Str::random(6));
        @mkdir($this->carpeta, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->carpeta.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->carpeta);
        parent::tearDown();
    }

    private function producto(int $legado, float $precio, array $extra = []): Producto
    {
        $p = Producto::create($extra + [
            'nombre' => 'Prod '.Str::random(6), 'concentracion' => '5G', 'laboratorio' => 'Lab', 'presentacion' => 'Sobre',
            'tipo' => 'UNIDAD', 'categoria' => 'General', 'precio' => $precio, 'stock' => 10,
        ]);
        DB::table('legado_sysvfarm_mapeo')->insert([
            'entidad' => 'articulo', 'id_legado' => $legado, 'id_destino' => $p->id, 'metodo' => 'prueba',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $p;
    }

    private function csv(array $filas): void
    {
        $f = fopen($this->carpeta.'/articulos.csv', 'wb');
        fputcsv($f, ['num_art', 'nomart', 'unidad', 'equiv', 'prevta', 'activo'], ',', '"', '');
        foreach ($filas as $fila) {
            fputcsv($f, $fila, ',', '"', '');
        }
        fclose($f);
    }

    public function test_simula_sin_escribir_y_aplica_con_la_opcion(): void
    {
        $magnesol = $this->producto(10, 33.00);                 // precio de caja guardado como unidad
        $dobesilato = $this->producto(11, 1.00);
        $frasco = $this->producto(12, 15.00);
        $manual = $this->producto(13, 2.00, ['venta_fraccionada' => true, 'unidades_por_blister' => 10, 'blisters_por_caja' => 2]);
        $this->csv([
            [10, 'MAGNESOL NARANJA', 'UND', '33', '1.00', '1'],
            [11, 'DOBESILATO', 'UND', '100', '1.00', '1'],
            [12, 'JARABE', 'FRASCO', '12', '15.00', '1'],
            [13, 'YA CONFIGURADO', 'UND', '20', '2.00', '1'],
        ]);

        $this->artisan('legado:cargar-equivalencias', ['carpeta' => $this->carpeta])->assertSuccessful();
        $this->assertFalse((bool) $magnesol->fresh()->venta_fraccionada, 'Sin --aplicar no se escribe nada.');
        $this->assertFileExists($this->carpeta.'/equivalencias.csv');

        $this->artisan('legado:cargar-equivalencias', ['carpeta' => $this->carpeta, '--aplicar' => true])->assertSuccessful();

        $m = $magnesol->fresh();
        $this->assertTrue((bool) $m->venta_fraccionada);
        $this->assertNull($m->unidades_por_blister);
        $this->assertSame(33, (int) $m->blisters_por_caja);
        $this->assertEqualsWithDelta(1.00, (float) $m->precio, 0.001, 'La unidad vuelve al precio de SYSVGES.');
        $this->assertEqualsWithDelta(33.00, (float) $m->precio_caja, 0.001);

        $d = $dobesilato->fresh();
        $this->assertSame(100, (int) $d->blisters_por_caja);
        $this->assertEqualsWithDelta(1.00, (float) $d->precio, 0.001);
        $this->assertNull($d->precio_caja, 'Sin precio propio, la caja vale precio × equiv.');

        $this->assertFalse((bool) $frasco->fresh()->venta_fraccionada, 'Una unidad distinta de UND no se toca.');
        $this->assertSame(10, (int) $manual->fresh()->unidades_por_blister, 'Lo configurado a mano no se toca.');
    }
}
