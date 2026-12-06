<?php

namespace Tests\Feature;

use App\Models\Lote;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CompararSysvfarmTest extends TestCase
{
    use RefreshDatabase;

    public function test_detecta_stock_codigo_precio_y_altas_sin_escribir_nada(): void
    {
        $p = Producto::create(['nombre' => 'PARACETAMOL', 'concentracion' => '500 mg', 'laboratorio' => 'Lab',
            'presentacion' => 'Caja', 'tipo' => 'medicamento', 'categoria' => 'General', 'precio' => 1.50, 'stock' => 10]);
        Lote::create(['producto_id' => $p->id, 'codigo_lote' => 'L1', 'cantidad_inicial' => 10, 'cantidad_actual' => 10,
            'fecha_vencimiento' => now()->addYear()->toDateString(), 'estado' => 'activo']);
        DB::table('legado_sysvfarm_mapeo')->insert(['entidad' => 'articulo', 'id_legado' => 7, 'id_destino' => $p->id,
            'metodo' => 'creado', 'created_at' => now(), 'updated_at' => now()]);

        $dir = storage_path('framework/testing/comparar-'.uniqid());
        mkdir($dir, 0777, true);
        file_put_contents("{$dir}/articulos.csv", "\xEF\xBB\xBF\"num_art\",\"nomart\",\"codbar\",\"prevta\",\"activo\",\"stock\"\n"
            ."\"7\",\"PARACETAMOL 500\",\"7750182000123\",\"1.80\",\"1\",\"6\"\n"
            ."\"99\",\"PRODUCTO NUEVO\",\"\",\"5.00\",\"1\",\"3\"\n");

        $this->artisan('legado:comparar-sysvfarm', ['carpeta' => $dir])->assertSuccessful();

        $csv = file_get_contents("{$dir}/comparacion.csv");
        $this->assertStringContainsString('stock_distinto', $csv);
        $this->assertStringContainsString('diferencia -4', $csv);
        $this->assertStringContainsString('falta_codigo_barras', $csv);
        $this->assertStringContainsString('precio_distinto', $csv);
        $this->assertStringContainsString('nuevo_en_legado', $csv);
        $this->assertNull($p->fresh()->codigo_barras);
        $this->assertEquals(1.50, (float) $p->fresh()->precio);
    }
}
