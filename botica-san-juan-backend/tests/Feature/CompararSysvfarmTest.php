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

    public function test_la_tabla_resumen_cuenta_las_filas_reales_de_comparacion_csv(): void
    {
        $base = ['concentracion' => '500 mg', 'laboratorio' => 'Lab', 'presentacion' => 'Caja',
            'tipo' => 'medicamento', 'categoria' => 'General', 'precio' => 2.00, 'stock' => 5];
        foreach ([1 => 'UNO', 2 => 'DOS'] as $numArt => $nombre) {
            $p = Producto::create(['nombre' => $nombre] + $base);
            Lote::create(['producto_id' => $p->id, 'codigo_lote' => "L{$numArt}", 'cantidad_inicial' => 5, 'cantidad_actual' => 5,
                'fecha_vencimiento' => now()->addYear()->toDateString(), 'estado' => 'activo']);
            DB::table('legado_sysvfarm_mapeo')->insert(['entidad' => 'articulo', 'id_legado' => $numArt, 'id_destino' => $p->id,
                'metodo' => 'creado', 'created_at' => now(), 'updated_at' => now()]);
        }

        $dir = storage_path('framework/testing/comparar-'.uniqid());
        mkdir($dir, 0777, true);
        file_put_contents("{$dir}/articulos.csv", "\"num_art\",\"nomart\",\"codbar\",\"prevta\",\"activo\",\"stock\"\n"
            ."\"1\",\"UNO\",\"\",\"2.00\",\"1\",\"9\"\n"
            ."\"2\",\"DOS\",\"\",\"2.00\",\"1\",\"1\"\n"
            ."\"50\",\"NUEVO A\",\"\",\"3.00\",\"1\",\"2\"\n"
            ."\"51\",\"NUEVO B\",\"\",\"3.00\",\"1\",\"0\"\n"
            ."\"52\",\"NUEVO C\",\"\",\"3.00\",\"1\",\"4\"\n");

        $this->artisan('legado:comparar-sysvfarm', ['carpeta' => $dir])
            ->expectsTable(['Diferencia', 'Filas'], [
                ['nuevo_en_legado', 3],
                ['stock_distinto', 2],
                ['falta_codigo_barras', 0],
                ['codigo_distinto', 0],
                ['precio_distinto', 0],
                ['producto_borrado', 0],
            ])
            ->assertSuccessful();
    }
}
