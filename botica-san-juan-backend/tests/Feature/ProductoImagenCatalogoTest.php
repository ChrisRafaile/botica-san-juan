<?php

namespace Tests\Feature;

use App\Console\Commands\PoblarImagenesProductos;
use App\Models\Categoria;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductoImagenCatalogoTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $manifiestos = [];

    protected function tearDown(): void
    {
        foreach ($this->manifiestos as $ruta) {
            @unlink($ruta);
        }
        parent::tearDown();
    }

    private function categoria(): Categoria
    {
        return Categoria::firstOrCreate(['slug' => 'antibioticos'], ['nombre' => 'Antibioticos']);
    }

    private function crearProducto(array $atributos = []): Producto
    {
        return Producto::create(array_merge([
            'nombre' => 'AMOXICILINA 500MG X100 CAP PORTUGAL',
            'concentracion' => '500MG',
            'laboratorio' => 'PORTUGAL',
            'presentacion' => 'Unidad',
            'tipo' => 'UNIDAD',
            'categoria_id' => $this->categoria()->id,
            'stock' => 60,
            'precio' => 1.80,
            'requiere_receta' => true,
            'imagen' => PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO,
        ], $atributos));
    }

    /** Manifiesto en el formato actual: una entrada por foto, sin IDs. */
    private function manifiesto(array $imagenes): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'corr_').'.json';
        file_put_contents($ruta, json_encode(['fuente' => 'https://www.boticasperu.pe', 'imagenes' => $imagenes], JSON_UNESCAPED_UNICODE));
        $this->manifiestos[] = $ruta;

        return $ruta;
    }

    public function test_asigna_fotos_por_nombre_sin_usar_ids_y_es_idempotente(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/38530.webp', 'webp-amoxicilina');
        Storage::disk('public')->put('productos/12313-blister.webp', 'webp-apronax');

        $amoxicilina = $this->crearProducto();
        $apronax = $this->crearProducto([
            'nombre' => 'APRONAX 550MG X120 TAB BAYER',
            'concentracion' => '550MG',
            'laboratorio' => 'BAYER PERU S.A.',
        ]);
        $paracetamol = $this->crearProducto(['nombre' => 'PARACETAMOL 500MG X100 TAB PORTUGAL']);

        $ruta = $this->manifiesto([
            ['archivo' => '38530.webp', 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'presentacion' => 'Caja Envase Blister Cápsulas'],
            ['archivo' => '12313-blister.webp', 'nombre' => 'APRONAX', 'concentracion' => '550 mg', 'presentacion' => 'Caja Envase Blíster Tabletas Recubiertas'],
        ]);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Actualizados: 2 | Sin cambios: 0 | Sin coincidencia (respaldo): 1')
            ->assertSuccessful();

        $this->assertSame('storage/productos/38530.webp', $amoxicilina->fresh()->imagen);
        $this->assertSame('storage/productos/12313-blister.webp', $apronax->fresh()->imagen);
        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $paracetamol->fresh()->imagen);

        // Segunda ejecución: no cambia nada.
        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Actualizados: 0 | Sin cambios: 2 | Sin coincidencia (respaldo): 1')
            ->assertSuccessful();
    }

    public function test_con_bucket_sube_las_fotos_que_faltan_y_asigna_su_url_publica(): void
    {
        config(['filesystems.disco_imagenes_productos' => 'productos_nube']);
        Storage::fake('productos_nube', ['url' => 'https://cdn.botica.test']);
        Storage::fake('public');
        Storage::disk('public')->put('productos/38530.webp', 'webp-amoxicilina');
        $amoxicilina = $this->crearProducto(['imagen' => 'storage/productos/38530.webp']);
        $ruta = $this->manifiesto([
            ['archivo' => '38530.webp', 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'presentacion' => 'Caja Envase Blister Cápsulas'],
        ]);

        /* Sin la foto en el bucket y sin --subir-a-nube, sigue en local. */
        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Actualizados: 0 | Sin cambios: 1')
            ->assertSuccessful();
        $this->assertSame('storage/productos/38530.webp', $amoxicilina->fresh()->imagen);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta, '--subir-a-nube' => true])
            ->expectsOutputToContain('Fotos del catálogo subidas al bucket: 1')
            ->expectsOutputToContain('Actualizados: 1 | Sin cambios: 0')
            ->assertSuccessful();
        Storage::disk('productos_nube')->assertExists('productos/38530.webp');
        $this->assertSame('https://cdn.botica.test/productos/38530.webp', $amoxicilina->fresh()->imagen);

        /* La URL del bucket la sigue administrando el comando: no la toma por
           una foto personalizada ni la devuelve a local. */
        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Actualizados: 0 | Sin cambios: 1 | Sin coincidencia (respaldo): 0 | Archivos faltantes en disco: 0 | Restaurados a respaldo: 0 | Personalizadas (no se tocan): 0')
            ->assertSuccessful();
    }

    public function test_un_producto_ambiguo_no_recibe_foto_y_simular_no_escribe(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/20734-blister.webp', 'webp-dexametasona');

        $labogen = $this->crearProducto(['nombre' => 'DEXAMETASONA 4MG X 100 TAB LABOGEN', 'laboratorio' => 'LABOGEN']);
        $portugal = $this->crearProducto(['nombre' => 'DEXAMETASONA 4MG X 100TB PORTUGAL']);
        $ruta = $this->manifiesto([
            ['archivo' => '20734-blister.webp', 'nombre' => 'DEXAMETASONA', 'concentracion' => '4 mg', 'presentacion' => 'Caja Envase Blister Tabletas'],
        ]);

        /* Cada subcadena tiene que ser exclusiva de su línea: Mockery asigna
           cada escritura a la primera expectativa que coincide, y un
           '[Simulación]' a secas se tragaría también la línea del resumen. */
        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta, '--simular' => true])
            ->expectsOutputToContain('[Simulación] Catálogo analizado')
            ->expectsOutputToContain('Asignadas: 0 | Ambiguas: 1 | Sin pareja: 0')
            ->expectsOutputToContain('Ambiguas (no se asignan):')
            ->assertSuccessful();

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $labogen->fresh()->imagen);
        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $portugal->fresh()->imagen);
    }

    public function test_simular_informa_lo_que_asignaria_sin_tocar_la_base(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/38530.webp', 'webp-amoxicilina');
        $amoxicilina = $this->crearProducto();
        $ruta = $this->manifiesto([
            ['archivo' => '38530.webp', 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'presentacion' => 'Caja Envase Blister Cápsulas'],
        ]);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta, '--dry-run' => true])
            ->expectsOutputToContain('Actualizados: 1')
            ->expectsOutputToContain('Asignadas: 1')
            ->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $amoxicilina->fresh()->imagen);
    }

    public function test_acepta_el_formato_antiguo_e_ignora_sus_producto_id(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/38530.webp', 'webp-amoxicilina');
        $amoxicilina = $this->crearProducto();

        $ruta = tempnam(sys_get_temp_dir(), 'corr_').'.json';
        $this->manifiestos[] = $ruta;
        file_put_contents($ruta, json_encode(['correspondencias' => [
            // El 999 999 no existe: el ID ya no decide nada.
            ['producto_id' => 999999, 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg',
                'presentacion' => 'Caja Envase Blister Cápsulas', 'imagen' => 'storage/productos/38530.webp'],
        ]]));

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])->assertSuccessful();

        $this->assertSame('storage/productos/38530.webp', $amoxicilina->fresh()->imagen);
    }

    public function test_omite_la_foto_si_el_archivo_no_existe_en_disco(): void
    {
        Storage::fake('public');
        $amoxicilina = $this->crearProducto();
        $ruta = $this->manifiesto([
            ['archivo' => 'inexistente.webp', 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'presentacion' => ''],
        ]);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Archivos faltantes en disco: 1')
            ->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $amoxicilina->fresh()->imagen);
    }

    public function test_repone_rutas_rotas_pero_respeta_las_fotos_subidas_desde_el_panel(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/subida-vigente.jpg', 'jpg');

        $rota = $this->crearProducto(['nombre' => 'LORATADINA 10MG X100 TAB PORTUGAL', 'imagen' => 'storage/productos/archivo-eliminado.webp']);
        $local = $this->crearProducto(['nombre' => 'CETIRIZINA 10MG X100 TAB PORTUGAL', 'imagen' => 'storage/productos/subida-vigente.jpg']);
        $nube = $this->crearProducto(['nombre' => 'OMEPRAZOL 20MG X100 CAP PORTUGAL', 'imagen' => 'https://fotos.ejemplo.test/productos/omeprazol.webp']);
        $ruta = $this->manifiesto([]);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Restaurados a respaldo: 1 | Personalizadas (no se tocan): 2')
            ->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $rota->fresh()->imagen);
        $this->assertSame('storage/productos/subida-vigente.jpg', $local->fresh()->imagen);
        $this->assertSame('https://fotos.ejemplo.test/productos/omeprazol.webp', $nube->fresh()->imagen);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Restaurados a respaldo: 0')
            ->assertSuccessful();
    }

    public function test_una_foto_subida_no_se_pisa_aunque_el_manifiesto_tenga_pareja(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/38530.webp', 'webp-amoxicilina');
        $amoxicilina = $this->crearProducto(['imagen' => 'https://fotos.ejemplo.test/productos/propia.webp']);
        $ruta = $this->manifiesto([
            ['archivo' => '38530.webp', 'nombre' => 'AMOXICILINA', 'concentracion' => '500 mg', 'presentacion' => 'Caja Envase Blister Cápsulas'],
        ]);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])->assertSuccessful();

        $this->assertSame('https://fotos.ejemplo.test/productos/propia.webp', $amoxicilina->fresh()->imagen);
    }

    public function test_las_fotos_excluidas_no_se_asignan_y_se_retiran(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('productos/28640-tableta.webp', 'webp-gravol-con-cintillo');

        $gravol = $this->crearProducto([
            'nombre' => 'GRAVOL 50MG CJA X100 TAB',
            'laboratorio' => 'MEDIFARMA',
            'imagen' => 'storage/productos/28640-tableta.webp',
        ]);
        $ruta = $this->manifiesto([
            ['archivo' => '28640-tableta.webp', 'nombre' => 'GRAVOL', 'concentracion' => '50 mg', 'presentacion' => 'Caja Envase Blister Tabletas'],
        ]);

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Restaurados a respaldo: 1')
            ->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $gravol->fresh()->imagen);
    }

    public function test_un_manifiesto_ilegible_falla_sin_escribir(): void
    {
        $producto = $this->crearProducto(['imagen' => 'storage/productos/38530.webp']);
        $ruta = tempnam(sys_get_temp_dir(), 'corr_').'.json';
        $this->manifiestos[] = $ruta;
        file_put_contents($ruta, '{"otra_cosa": []}');

        $this->artisan('catalogo:poblar-imagenes', ['--archivo' => $ruta])
            ->expectsOutputToContain('Formato inválido')
            ->assertFailed();

        $this->assertSame('storage/productos/38530.webp', $producto->fresh()->imagen);
    }

    public function test_el_manifiesto_versionado_es_legible_y_no_depende_de_ids(): void
    {
        $datos = json_decode((string) file_get_contents(database_path('data/correspondencia_imagenes.json')), true);

        $this->assertIsArray($datos['imagenes'] ?? null);
        $this->assertCount(99, $datos['imagenes']);
        foreach ($datos['imagenes'] as $item) {
            $this->assertArrayNotHasKey('producto_id', $item);
            $this->assertNotSame('', $item['nombre']);
            $this->assertFileExists(storage_path('app/public/productos/'.$item['archivo']));
        }
    }

    public function test_api_productos_y_catalogo_exponen_rutas_reales_y_respaldo(): void
    {
        $conFoto = $this->crearProducto(['nombre' => 'AZITROMICINA', 'imagen' => 'storage/productos/14764.webp']);
        $enNube = $this->crearProducto(['nombre' => 'CETIRIZINA', 'imagen' => 'https://fotos.ejemplo.test/productos/c.webp']);
        $sinFoto = $this->crearProducto(['nombre' => 'IBUPROFENO']);

        $respLista = $this->getJson('/api/productos')->assertOk();
        $elementos = collect($respLista->json('data') ?? $respLista->json());

        $this->assertSame('storage/productos/14764.webp', $elementos->firstWhere('id', $conFoto->id)['imagen']);
        $this->assertSame('https://fotos.ejemplo.test/productos/c.webp', $elementos->firstWhere('id', $enNube->id)['imagen']);
        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $elementos->firstWhere('id', $sinFoto->id)['imagen']);

        $this->getJson("/api/productos/{$conFoto->id}")
            ->assertOk()
            ->assertJsonPath('imagen', 'storage/productos/14764.webp');

        $this->getJson("/api/catalogo/{$conFoto->id}")
            ->assertOk()
            ->assertJsonPath('datos.imagen', 'storage/productos/14764.webp');
    }
}
