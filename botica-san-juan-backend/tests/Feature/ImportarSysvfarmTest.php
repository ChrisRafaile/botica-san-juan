<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Lote;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * La migración desde SYSVGES no puede inventar stock, unir fichas por
 * parecido ni repetir movimientos al ejecutarse dos veces.
 */
class ImportarSysvfarmTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = storage_path('framework/testing/sysvfarm-'.uniqid());
        File::ensureDirectoryExists($this->carpeta);

        $this->csv('articulos', ['num_art', 'nroart', 'nomart', 'codbar', 'laboratorio', 'principio_activo', 'codmed', 'unidad', 'codmed2', 'equiv', 'precom', 'prevta', 'preven1', 'preven2', 'preven3', 'cos_pro', 'cos_ult', 'stkmin', 'stkmax', 'igvact', 'activo', 'fecven', 'fecreg', 'stock'], [
            [1, '000001', 'PARACETAMOL 500MG X100 TAB', '775000000001', 'GENERICOS', 'PARACETAMOL', '01', 'UND', '01', 1, 0.05, 0.10, 0, 0, 0, 0.05, 0.05, 10, 0, 0, 1, '1900-01-01', '2022-01-01', '30.0000'],
            [2, '000002', 'IBUPROFENO 400MG X10 TAB', '', 'PORTUGAL', 'IBUPROFENO', '01', 'UND', '01', 1, 0.5, 1.50, 0, 0, 0, 0.5, 0.5, 5, 0, 0, 1, '1900-01-01', '2026-11-01', '5.0000'],
            [3, '000003', 'PRODUCTO VIEJO SIN USO', '', 'GENERICOS', '', '01', 'UND', '01', 1, 1, 2, 0, 0, 0, 1, 1, 0, 0, 0, 0, '1900-01-01', '2015-01-01', '0.0000'],
            [4, '000004', 'ARTICULO SIN PRECIO', '', 'GENERICOS', '', '01', 'UND', '01', 1, 1, 0, 0, 0, 0, 1, 1, 0, 0, 0, 1, '1900-01-01', '2026-01-01', '3.0000'],
        ]);
        $this->csv('proveedores', ['num_prov', 'codprov', 'razprov', 'rucprov', 'dirprov', 'telprov', 'activo'], [
            [1, '00001', 'DROGUERIA PRUEBA SAC', '20123456789', 'AV. LIMA 123', '999888777', 1],
            [2, '00002', 'DROGUERIA PRUEBA S.A.C.', '20123456789', '', '', 1],
        ]);
        $this->csv('compras_lotes', ['num_com', 'coddoc', 'nrodoc', 'feccom', 'num_prov', 'total_compra', 'item', 'num_art', 'canart', 'codmed', 'preart', 'nrolote', 'fecven'], [
            [100, '12', '001-00000010', '2026-01-10', 1, 25.00, 1, 1, '50.0000', '01', '0.050', 'L-OLD', '2027-06-01'],
            [101, '12', '001-00000020', '2026-11-20', 2, 10.00, 1, 1, '20.0000', '01', '0.055', 'L-NEW', '2028-01-01'],
            /* En cajas: no coincide con la unidad de la ficha y no debe usarse. */
            [101, '12', '001-00000020', '2026-11-20', 2, 10.00, 2, 1, '2.0000', '02', '5.000', 'L-CAJA', '2028-02-01'],
        ]);
        $this->csv('correlativos', ['coddoc', 'desdoc', 'serie', 'ultimo'], [[17, 'BOLE.ELECT. A01', 'BA01', 'A01-0010294']]);
        $this->csv('extraccion', ['archivo', 'filas'], [['extraido_en', '2026-12-02T13:40:00']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    /** Igual que Export-Csv de Windows PowerShell: BOM, todo entrecomillado y CRLF. */
    private function csv(string $nombre, array $cabecera, array $filas): void
    {
        $linea = fn (array $campos) => implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $campos))."\r\n";
        $contenido = "\xEF\xBB\xBF".$linea($cabecera);
        foreach ($filas as $fila) {
            $contenido .= $linea($fila);
        }
        file_put_contents("{$this->carpeta}/{$nombre}.csv", $contenido);
    }

    private function productoExistente(): Producto
    {
        $p = Producto::create([
            'nombre' => 'PARACETAMOL', 'concentracion' => '500 mg', 'presentacion' => 'Caja',
            'laboratorio' => 'GENERICOS', 'tipo' => 'TABLETA', 'stock' => 7, 'precio' => 0.20,
            'codigo_barras' => '775000000001',
        ]);
        Lote::create([
            'producto_id' => $p->id, 'codigo_lote' => 'INICIAL', 'cantidad_inicial' => 7,
            'cantidad_actual' => 7, 'estado' => 'activo',
        ]);

        return $p;
    }

    public function test_la_simulacion_no_escribe_nada(): void
    {
        $this->productoExistente();

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta])->assertSuccessful();

        $this->assertSame(1, Producto::count());
        $this->assertSame(0, Proveedor::count());
        $this->assertSame(0, MovimientoStock::count());
        $this->assertSame(0, DB::table('legado_sysvfarm_mapeo')->count());
        $this->assertNotEmpty(glob("{$this->carpeta}/informe-*/productos.csv"));
    }

    public function test_aplica_el_corte_con_lotes_reconstruidos_y_es_idempotente(): void
    {
        $existente = $this->productoExistente();
        $opciones = ['carpeta' => $this->carpeta, '--aplicar' => true, '--crear-productos' => true, '--cargar-stock' => true];

        $this->artisan('legado:importar-sysvfarm', $opciones)->assertSuccessful();

        /* Emparejado por código de barras: el stock pasa al de SYSVGES y se reparte
           entre las compras más recientes. La línea en cajas no se usa. */
        $existente->refresh();
        $this->assertSame(30, $existente->stock);
        $lotes = Lote::where('producto_id', $existente->id)->get()->keyBy('codigo_lote');
        $this->assertSame(0, $lotes['INICIAL']->cantidad_actual);
        $this->assertSame(20, $lotes['L-NEW']->cantidad_actual);
        $this->assertSame('2028-01-01', $lotes['L-NEW']->fecha_vencimiento->toDateString());
        $this->assertSame(10, $lotes['L-OLD']->cantidad_actual);
        $this->assertFalse($lotes->has('L-CAJA'));
        $this->assertSame(23, (int) MovimientoStock::where('producto_id', $existente->id)->sum('cantidad'));
        $this->assertNotNull($lotes['L-NEW']->compra_id);
        $this->assertSame('SYSV-101', Compra::find($lotes['L-NEW']->compra_id)->numero_compra);

        /* Nuevo con stock y sin compras: todo va al lote sin código. */
        $nuevo = Producto::where('nombre', 'IBUPROFENO 400MG X10 TAB')->firstOrFail();
        $this->assertSame(5, $nuevo->stock);
        $this->assertSame('400MG', $nuevo->concentracion);
        $this->assertSame('SYSVGES-SIN-LOTE', Lote::where('producto_id', $nuevo->id)->value('codigo_lote'));

        /* Ni el catálogo viejo sin movimiento ni lo que no tiene precio se crean. */
        $this->assertSame(2, Producto::count());

        /* Dos códigos de SYSVGES con el mismo RUC son un solo proveedor. */
        $this->assertSame(1, Proveedor::count());
        $this->assertSame(1, DB::table('legado_sysvfarm_mapeo')->where('entidad', 'proveedor')->distinct()->count('id_destino'));

        $movimientos = MovimientoStock::count();
        $this->artisan('legado:importar-sysvfarm', $opciones)->assertSuccessful();

        $this->assertSame($movimientos, MovimientoStock::count());
        $this->assertSame(2, Producto::count());
        $this->assertSame(30, $existente->fresh()->stock);
    }

    public function test_no_empareja_cuando_el_nombre_corresponde_a_dos_productos(): void
    {
        foreach (['Caja', 'Frasco'] as $presentacion) {
            Producto::create([
                'nombre' => 'PARACETAMOL 500MG X100 TAB', 'concentracion' => '', 'presentacion' => $presentacion,
                'laboratorio' => 'GENERICOS', 'tipo' => 'TABLETA', 'stock' => 0, 'precio' => 1,
            ]);
        }

        $this->csv('articulos', ['num_art', 'nomart', 'codbar', 'laboratorio', 'principio_activo', 'codmed', 'unidad', 'prevta', 'stkmin', 'activo', 'stock'], [
            [1, 'PARACETAMOL 500MG X100 TAB', '', 'GENERICOS', '', '01', 'UND', 0.1, 0, 1, '30'],
        ]);

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta, '--aplicar' => true, '--cargar-stock' => true])
            ->assertSuccessful();

        $this->assertSame(0, (int) Producto::sum('stock'));
        $this->assertSame(0, DB::table('legado_sysvfarm_mapeo')->where('entidad', 'articulo')->count());
        $informe = file_get_contents(glob("{$this->carpeta}/informe-*/productos.csv")[0]);
        $this->assertStringContainsString('ambiguo', $informe);
    }
    /** Producto ya importado: su artículo SYSVGES está en el mapeo y tiene 300 unidades. */
    private function complejoBMapeado(): Producto
    {
        $p = Producto::create([
            'nombre' => 'COMPLEJO B X300 CAP PORTUGAL', 'concentracion' => '', 'presentacion' => 'Unidad',
            'laboratorio' => 'PORTUGAL', 'tipo' => 'UNIDAD', 'stock' => 300, 'precio' => 0.10,
            'codigo_barras' => '7700000000300',
        ]);
        Lote::create(['producto_id' => $p->id, 'codigo_lote' => '2047656', 'cantidad_inicial' => 300,
            'cantidad_actual' => 300, 'fecha_vencimiento' => '2029-04-30', 'estado' => 'activo']);
        DB::table('legado_sysvfarm_mapeo')->insert(['entidad' => 'articulo', 'id_legado' => 4216, 'id_destino' => $p->id,
            'metodo' => 'creado', 'created_at' => now(), 'updated_at' => now()]);

        return $p;
    }

    public function test_un_articulo_sin_mapeo_no_se_empareja_con_un_producto_que_ya_es_de_otro_articulo(): void
    {
        $producto = $this->complejoBMapeado();
        $cabecera = ['num_art', 'nomart', 'codbar', 'laboratorio', 'principio_activo', 'codmed', 'unidad', 'prevta', 'stkmin', 'activo', 'stock'];
        $this->csv('articulos', $cabecera, [
            /* Fichas viejas de SYSVGES con el mismo nombre (y una con el mismo código), sin stock. */
            [4119, 'COMPLEJO B X300 CAP PORTUGAL', '', 'PORTUGAL', '', '01', 'UND', 0.1, 0, 1, '0'],
            [4216, 'COMPLEJO B X300 CAP PORTUGAL', '7700000000300', 'PORTUGAL', '', '01', 'UND', 0.1, 0, 1, '300'],
            [9692, 'COMPLEJO B X300 CAP PORTUGAL', '7700000000300', 'PORTUGAL', '', '01', 'UND', 0.1, 0, 1, '0'],
        ]);
        $this->csv('compras_lotes', ['num_com', 'coddoc', 'nrodoc', 'feccom', 'num_prov', 'total_compra', 'item', 'num_art', 'canart', 'codmed', 'preart', 'nrolote', 'fecven'], [
            [3564, '12', '001-00000099', '2026-10-21', 1, 15.00, 1, 4216, '300.0000', '01', '0.050', '2047656', '2029-04-30'],
        ]);

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta])
            ->expectsOutputToContain('2 artículos de SYSVGES coinciden con productos que ya tienen otro artículo asignado')
            ->assertSuccessful();

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta, '--aplicar' => true, '--cargar-stock' => true])
            ->assertSuccessful();

        $this->assertSame(300, $producto->fresh()->stock);
        $this->assertSame(300, (int) Lote::where('producto_id', $producto->id)->sum('cantidad_actual'));
        $this->assertSame([4216], DB::table('legado_sysvfarm_mapeo')->where('entidad', 'articulo')->pluck('id_legado')->map(fn ($v) => (int) $v)->all());
        $informe = file_get_contents(collect(glob("{$this->carpeta}/informe-*/productos.csv"))->sort()->last());
        $this->assertSame(2, substr_count($informe, ',colision,'));
        $this->assertStringContainsString('que ya es del artículo SYSVGES 4216', $informe);
    }

    public function test_actualizar_codigos_reemplaza_el_codigo_de_un_producto_mapeado_solo_con_la_opcion(): void
    {
        $producto = $this->complejoBMapeado();
        $this->csv('articulos', ['num_art', 'nomart', 'codbar', 'laboratorio', 'principio_activo', 'codmed', 'unidad', 'prevta', 'stkmin', 'activo', 'stock'], [
            [4216, 'COMPLEJO B X300 CAP PORTUGAL', '7709658360179', 'PORTUGAL', '', '01', 'UND', 0.1, 0, 1, '300'],
        ]);

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta, '--aplicar' => true])->assertSuccessful();
        $this->assertSame('7700000000300', $producto->fresh()->codigo_barras);

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta])
            ->expectsOutputToContain('Código de barras a reemplazar')
            ->assertSuccessful();
        $this->assertSame('7700000000300', $producto->fresh()->codigo_barras);

        $this->artisan('legado:importar-sysvfarm', ['carpeta' => $this->carpeta, '--aplicar' => true, '--actualizar-codigos' => true])
            ->assertSuccessful();
        $this->assertSame('7709658360179', $producto->fresh()->codigo_barras);
    }
}
