<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * `sunat:aplicar-afectacion` traslada al catálogo lo que la botica declaró a la
 * SUNAT: empareja por código (nroart→num_art→mapeo) y, de respaldo, por nombre;
 * deja los conflictos en 10 y los exporta para el contador.
 */
class AplicarAfectacionSunatTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = storage_path('framework/testing/afectacion-'.uniqid());
        File::ensureDirectoryExists($this->carpeta);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_aplica_exonerados_por_codigo_y_por_nombre_y_deja_conflictos_en_10(): void
    {
        $paracetamol = $this->producto('PARACETAMOL 500 MG');   // exonerado por código
        $ibuprofeno = $this->producto('IBUPROFENO 400 MG');     // gravado por código
        $dicloxa = $this->producto('DICLOXACILINA 500 MG');     // conflicto -> 10
        $amoxi = $this->producto('AMOXICILINA 500 MG');         // exonerado por nombre

        // El puente de la migración: num_art -> producto.
        $this->mapear(10, $paracetamol->id);
        $this->mapear(20, $ibuprofeno->id);
        $this->mapear(30, $dicloxa->id);
        // Amoxicilina NO tiene mapeo: forzará el emparejamiento por nombre.

        // articulos.csv: nroart -> num_art (el código del comprobante es el nroart).
        $this->articulosCsv([
            ['num_art' => 10, 'nroart' => '05456', 'nomart' => 'PARACETAMOL JBE 60ML'],
            ['num_art' => 20, 'nroart' => '012718', 'nomart' => 'IBUPROFENO 400MG X100'],
            ['num_art' => 30, 'nroart' => '04250', 'nomart' => 'DICLOXACILINA 500MG X100'],
        ]);

        $json = $this->jsonAfectacion([
            ['codigo' => '05456', 'descripcion' => 'PARACETAMOL JBE 60ML', 'afectacion' => '20', 'conflicto' => false, 'veces' => 40, 'detalle_conteo' => 'Exonerado:40'],
            ['codigo' => '012718', 'descripcion' => 'IBUPROFENO 400MG X100', 'afectacion' => '10', 'conflicto' => false, 'veces' => 60, 'detalle_conteo' => 'Gravado:60'],
            ['codigo' => '04250', 'descripcion' => 'DICLOXACILINA 500MG X100', 'afectacion' => '20', 'conflicto' => true, 'veces' => 38, 'detalle_conteo' => 'Exonerado:30 Gravado:8'],
            // Sin código útil: se empareja por nombre (normalizado) con el producto.
            ['codigo' => '99999', 'descripcion' => 'amoxicilina   500 mg', 'afectacion' => '20', 'conflicto' => false, 'veces' => 12, 'detalle_conteo' => 'Exonerado:12'],
            // Código inexistente en el catálogo: se omite.
            ['codigo' => '88888', 'descripcion' => 'PRODUCTO FANTASMA QUE NO EXISTE', 'afectacion' => '20', 'conflicto' => false, 'veces' => 5, 'detalle_conteo' => 'Exonerado:5'],
        ]);

        $salida = $this->carpeta.'/conflictos.csv';

        $this->artisan('sunat:aplicar-afectacion', [
            'afectacion' => $json,
            '--extraccion' => $this->carpeta,
            '--salida' => $salida,
            '--aplicar' => true,
        ])->assertSuccessful();

        $this->assertSame(Producto::EXONERADO, $paracetamol->fresh()->tipo_afectacion_igv, 'exonerado por código');
        $this->assertSame(Producto::GRAVADO, $ibuprofeno->fresh()->tipo_afectacion_igv, 'gravado por código');
        $this->assertSame(Producto::GRAVADO, $dicloxa->fresh()->tipo_afectacion_igv, 'conflicto se deja en 10');
        $this->assertSame(Producto::EXONERADO, $amoxi->fresh()->tipo_afectacion_igv, 'exonerado por nombre');

        // El espejo booleano se mantuvo coherente (lo hace el modelo al guardar).
        $this->assertFalse($paracetamol->fresh()->afecto_igv);
        $this->assertTrue($ibuprofeno->fresh()->afecto_igv);

        // El CSV de conflictos trae la dicloxacilina, con su producto y defecto 10.
        $this->assertFileExists($salida);
        $csv = file_get_contents($salida);
        $this->assertStringContainsString('04250', $csv);
        $this->assertStringContainsString('DICLOXACILINA 500MG X100', $csv);
        $this->assertStringContainsString((string) $dicloxa->id, $csv);
        $this->assertStringNotContainsString('05456', $csv); // los no-conflicto no entran
    }

    public function test_sin_aplicar_no_escribe_en_la_base(): void
    {
        $producto = $this->producto('PARACETAMOL 500 MG');
        $this->mapear(10, $producto->id);
        $this->articulosCsv([['num_art' => 10, 'nroart' => '05456', 'nomart' => 'PARACETAMOL']]);
        $json = $this->jsonAfectacion([
            ['codigo' => '05456', 'descripcion' => 'PARACETAMOL', 'afectacion' => '20', 'conflicto' => false, 'veces' => 9, 'detalle_conteo' => 'Exonerado:9'],
        ]);

        $this->artisan('sunat:aplicar-afectacion', [
            'afectacion' => $json,
            '--extraccion' => $this->carpeta,
            '--salida' => $this->carpeta.'/c.csv',
        ])->assertSuccessful();

        $this->assertSame(Producto::GRAVADO, $producto->fresh()->tipo_afectacion_igv, 'la simulación no cambia nada');
    }

    public function test_json_ilegible_falla_sin_reventar(): void
    {
        $this->artisan('sunat:aplicar-afectacion', [
            'afectacion' => $this->carpeta.'/no-existe.json',
        ])->assertFailed();
    }

    private function producto(string $nombre): Producto
    {
        return Producto::create([
            'nombre' => $nombre,
            'concentracion' => '',
            'laboratorio' => 'Lab',
            'presentacion' => 'Caja',
            'tipo' => 'medicamento',
            'categoria' => 'General',
            'precio' => 10,
            'stock' => 100,
        ]);
    }

    private function mapear(int $numArt, int $productoId): void
    {
        DB::table('legado_sysvfarm_mapeo')->insert([
            'entidad' => 'articulo',
            'id_legado' => $numArt,
            'id_destino' => $productoId,
            'metodo' => 'creado',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param list<array<string,mixed>> $filas */
    private function articulosCsv(array $filas): void
    {
        $cabecera = ['num_art', 'nroart', 'nomart'];
        $linea = fn (array $campos) => implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $campos))."\r\n";
        $contenido = "\xEF\xBB\xBF".$linea($cabecera);
        foreach ($filas as $f) {
            $contenido .= $linea([$f['num_art'], $f['nroart'], $f['nomart']]);
        }
        file_put_contents($this->carpeta.'/articulos.csv', $contenido);
    }

    /** @param list<array<string,mixed>> $entradas */
    private function jsonAfectacion(array $entradas): string
    {
        $ruta = $this->carpeta.'/afectacion.json';
        file_put_contents($ruta, json_encode($entradas, JSON_UNESCAPED_UNICODE));

        return $ruta;
    }
}
