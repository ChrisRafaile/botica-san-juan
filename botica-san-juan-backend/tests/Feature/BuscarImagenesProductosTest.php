<?php

namespace Tests\Feature;

use App\Console\Commands\PoblarImagenesProductos;
use App\Models\Categoria;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BuscarImagenesProductosTest extends TestCase
{
    use RefreshDatabase;

    private const EAN_VALIDO_1 = '7750831017649';

    private const EAN_VALIDO_2 = '96385074';

    private const EAN_VALIDO_3 = '036000291452';

    private function categoria(): Categoria
    {
        return Categoria::firstOrCreate(['slug' => 'analgesicos'], ['nombre' => 'Analgésicos']);
    }

    private function crearProducto(array $atributos = []): Producto
    {
        return Producto::create(array_merge([
            'nombre' => 'PARACETAMOL 500MG X100 TAB',
            'concentracion' => '500MG',
            'laboratorio' => 'PORTUGAL',
            'presentacion' => 'Caja',
            'tipo' => 'UNIDAD',
            'categoria_id' => $this->categoria()->id,
            'stock' => 25,
            'precio' => 2.50,
            'requiere_receta' => false,
            'imagen' => PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO,
            'codigo_barras' => self::EAN_VALIDO_1,
        ], $atributos));
    }

    private function generarImagenPng(int $ancho = 900, int $alto = 600): string
    {
        $img = imagecreatetruecolor($ancho, $alto);
        $fondo = imagecolorallocate($img, 240, 246, 250);
        $primario = imagecolorallocate($img, 18, 130, 162);
        $acento = imagecolorallocate($img, 235, 94, 40);
        imagefilledrectangle($img, 0, 0, $ancho, $alto, $fondo);
        imagefilledrectangle($img, (int) ($ancho * 0.2), (int) ($alto * 0.2), (int) ($ancho * 0.8), (int) ($alto * 0.8), $primario);
        imagefilledellipse($img, intdiv($ancho, 2), intdiv($alto, 2), (int) ($ancho * 0.3), (int) ($alto * 0.3), $acento);

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    public function test_busca_en_open_food_facts_convierte_a_webp_y_guarda_en_disco_por_defecto(): void
    {
        config(['filesystems.default' => 'public']);
        Storage::fake('public');

        $producto = $this->crearProducto([
            'nombre' => 'ENSURE ADVANCE VAINILLA',
            'codigo_barras' => self::EAN_VALIDO_1,
        ]);

        Http::fake([
            'world.openfoodfacts.org/api/v2/product/'.self::EAN_VALIDO_1.'.json*' => Http::response([
                'status' => 1,
                'product' => [
                    'image_front_url' => 'https://cdn.ejemplo.test/foto-ensure.png',
                ],
            ], 200),
            'cdn.ejemplo.test/foto-ensure.png' => Http::response(
                $this->generarImagenPng(1000, 800),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        $this->artisan('catalogo:buscar-imagenes')
            ->expectsOutputToContain('open_food_facts')
            ->expectsOutputToContain('Procesados: 1 | Actualizados: 1 | Sin imagen: 0')
            ->assertSuccessful();

        $ruta = 'productos/'.self::EAN_VALIDO_1.'.webp';
        Storage::disk('public')->assertExists($ruta);

        $guardado = Storage::disk('public')->get($ruta);
        $this->assertNotNull($guardado);
        $this->assertSame('RIFF', substr($guardado, 0, 4));
        $this->assertSame('WEBP', substr($guardado, 8, 4));
        $this->assertLessThan(80 * 1024, strlen($guardado));

        $info = @getimagesizefromstring($guardado);
        $this->assertIsArray($info);
        $this->assertSame(600, $info[0]);
        $this->assertSame(480, $info[1]);

        $this->assertSame('storage/'.$ruta, $producto->fresh()->imagen);
    }

    public function test_hace_fallback_entre_fuentes_y_descarta_imagenes_corruptas(): void
    {
        config(['filesystems.default' => 'public']);
        Storage::fake('public');

        $producto = $this->crearProducto([
            'nombre' => 'BLOQUEADOR SOLAR FPS 50',
            'codigo_barras' => self::EAN_VALIDO_2,
        ]);

        Http::fake([
            // 1. Open Food Facts no lo tiene
            'world.openfoodfacts.org/api/v2/product/'.self::EAN_VALIDO_2.'.json*' => Http::response(['status' => 0], 200),
            // 2. Open Products Facts devuelve una imagen corrupta
            'world.openproductsfacts.org/api/v2/product/'.self::EAN_VALIDO_2.'.json*' => Http::response([
                'status' => 1,
                'product' => [
                    'image_front_url' => 'https://cdn.ejemplo.test/corrupta.jpg',
                ],
            ], 200),
            'cdn.ejemplo.test/corrupta.jpg' => Http::response('bytes-corruptos-no-imagen', 200, ['Content-Type' => 'image/jpeg']),
            // 3. UPCitemdb devuelve primero un placeholder y luego una imagen real
            'api.upcitemdb.com/prod/trial/lookup*' => Http::response([
                'code' => 'OK',
                'items' => [[
                    'images' => [
                        'https://cdn.ejemplo.test/no-image-placeholder.png',
                        'https://cdn.ejemplo.test/bloqueador-real.png',
                    ],
                ]],
            ], 200),
            'cdn.ejemplo.test/bloqueador-real.png' => Http::response(
                $this->generarImagenPng(500, 500),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        $this->artisan('catalogo:buscar-imagenes')
            ->expectsOutputToContain('upcitemdb')
            ->expectsOutputToContain('Procesados: 1 | Actualizados: 1 | Sin imagen: 0')
            ->assertSuccessful();

        $ruta = 'productos/'.self::EAN_VALIDO_2.'.webp';
        Storage::disk('public')->assertExists($ruta);
        $this->assertSame('storage/'.$ruta, $producto->fresh()->imagen);
    }

    public function test_guarda_url_publica_en_s3_cuando_filesystem_default_es_s3(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3', ['url' => 'https://fotos.boticasanjuan.pe']);

        $producto = $this->crearProducto([
            'nombre' => 'VITAMINA C 1000MG',
            'codigo_barras' => self::EAN_VALIDO_3,
        ]);

        Http::fake([
            'world.openfoodfacts.org/api/v2/product/'.self::EAN_VALIDO_3.'.json*' => Http::response([
                'status' => 1,
                'product' => [
                    'image_url' => 'https://cdn.ejemplo.test/vitamina-c.png',
                ],
            ], 200),
            'cdn.ejemplo.test/vitamina-c.png' => Http::response(
                $this->generarImagenPng(600, 600),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        $this->artisan('catalogo:buscar-imagenes')->assertSuccessful();

        $ruta = 'productos/'.self::EAN_VALIDO_3.'.webp';
        Storage::disk('s3')->assertExists($ruta);
        $this->assertSame('https://fotos.boticasanjuan.pe/'.$ruta, $producto->fresh()->imagen);
    }

    public function test_prioriza_stock_positivo_respeta_limite_y_solo_con_stock(): void
    {
        config(['filesystems.default' => 'public']);
        Storage::fake('public');

        $sinStock = $this->crearProducto([
            'nombre' => 'PRODUCTO SIN STOCK',
            'codigo_barras' => self::EAN_VALIDO_1,
            'stock' => 0,
        ]);
        $conStock = $this->crearProducto([
            'nombre' => 'PRODUCTO CON STOCK',
            'codigo_barras' => self::EAN_VALIDO_2,
            'stock' => 40,
        ]);
        $yaConFoto = $this->crearProducto([
            'nombre' => 'PRODUCTO CON FOTO PROPIA',
            'codigo_barras' => self::EAN_VALIDO_3,
            'stock' => 100,
            'imagen' => 'https://fotos.boticasanjuan.pe/productos/propia.webp',
        ]);
        $codigoInvalido = $this->crearProducto([
            'nombre' => 'PRODUCTO CODIGO INTERNO',
            'codigo_barras' => '12345',
            'stock' => 90,
        ]);

        Http::fake([
            'world.openfoodfacts.org/api/v2/product/*.json*' => Http::response([
                'status' => 1,
                'product' => ['image_front_url' => 'https://cdn.ejemplo.test/producto.png'],
            ], 200),
            'cdn.ejemplo.test/producto.png' => Http::response(
                $this->generarImagenPng(400, 400),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        // Con --limite=1 debe procesar primero el producto con stock > 0 y omitir el código inválido
        $this->artisan('catalogo:buscar-imagenes', ['--limite' => 1])
            ->expectsOutputToContain('Procesados: 1 | Actualizados: 1 | Sin imagen: 0 | Códigos inválidos omitidos: 1')
            ->assertSuccessful();

        $this->assertSame('storage/productos/'.self::EAN_VALIDO_2.'.webp', $conStock->fresh()->imagen);
        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $sinStock->fresh()->imagen);
        $this->assertSame('https://fotos.boticasanjuan.pe/productos/propia.webp', $yaConFoto->fresh()->imagen);
        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $codigoInvalido->fresh()->imagen);

        // Ahora con --solo-con-stock no debe tocar el producto con stock 0
        $this->artisan('catalogo:buscar-imagenes', ['--solo-con-stock' => true])
            ->expectsOutputToContain('Procesados: 0 | Actualizados: 0')
            ->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $sinStock->fresh()->imagen);
    }

    public function test_dry_run_simula_sin_guardar_en_storage_ni_en_base_de_datos(): void
    {
        config(['filesystems.default' => 'public']);
        Storage::fake('public');

        $producto = $this->crearProducto([
            'nombre' => 'ALCOHOL EN GEL',
            'codigo_barras' => self::EAN_VALIDO_1,
        ]);

        Http::fake([
            'world.openfoodfacts.org/api/v2/product/'.self::EAN_VALIDO_1.'.json*' => Http::response([
                'status' => 1,
                'product' => ['image_front_url' => 'https://cdn.ejemplo.test/alcohol.png'],
            ], 200),
            'cdn.ejemplo.test/alcohol.png' => Http::response(
                $this->generarImagenPng(400, 400),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        $this->artisan('catalogo:buscar-imagenes', ['--dry-run' => true])
            ->expectsOutputToContain('[Simulación] Procesados: 1 | Encontradas: 1')
            ->assertSuccessful();

        Storage::disk('public')->assertMissing('productos/'.self::EAN_VALIDO_1.'.webp');
        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $producto->fresh()->imagen);
    }

    public function test_maneja_errores_http_sin_detenerse_y_rechaza_limite_invalido(): void
    {
        config(['filesystems.default' => 'public']);
        Storage::fake('public');

        $producto = $this->crearProducto(['codigo_barras' => self::EAN_VALIDO_1]);

        Http::fake([
            'world.openfoodfacts.org/*' => Http::response('Server Error', 500),
            'world.openproductsfacts.org/*' => Http::response('Gateway Timeout', 504),
            'api.upcitemdb.com/*' => Http::response(['code' => 'TOO_MANY_REQUESTS'], 429),
        ]);

        $this->artisan('catalogo:buscar-imagenes')
            ->expectsOutputToContain('Procesados: 1 | Actualizados: 0 | Sin imagen: 1')
            ->assertSuccessful();

        $this->assertSame(PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO, $producto->fresh()->imagen);

        $this->artisan('catalogo:buscar-imagenes', ['--limite' => 0])
            ->expectsOutputToContain('--limite')
            ->assertFailed();
    }
}
