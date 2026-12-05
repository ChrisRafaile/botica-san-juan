<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Services\Catalogo\AlmacenImagenesProductos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Fotos subidas desde el panel: a R2/S3 cuando hay bucket (Render borra el
 * disco en cada despliegue) y al disco `public` cuando no.
 */
class AlmacenImagenesProductosTest extends TestCase
{
    use RefreshDatabase;

    private const VARIABLES = [
        'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_BUCKET', 'R2_ENDPOINT', 'R2_ACCOUNT_ID', 'R2_PUBLIC_URL',
        'R2_REGION', 'R2_USE_PATH_STYLE_ENDPOINT', 'AWS_BUCKET', 'AWS_URL',
    ];

    private const CDN = 'https://fotos.ejemplo.test';

    /** @var array<string, string|false> */
    private array $entornoOriginal = [];

    protected function tearDown(): void
    {
        foreach ($this->entornoOriginal as $nombre => $valor) {
            $this->fijarVariable($nombre, $valor === false ? null : $valor);
        }
        parent::tearDown();
    }

    private function fijarVariable(string $nombre, ?string $valor): void
    {
        if (! array_key_exists($nombre, $this->entornoOriginal)) {
            $this->entornoOriginal[$nombre] = getenv($nombre);
        }
        if ($valor === null) {
            putenv($nombre);
            unset($_ENV[$nombre], $_SERVER[$nombre]);

            return;
        }
        putenv("{$nombre}={$valor}");
        $_ENV[$nombre] = $_SERVER[$nombre] = $valor;
    }

    /**
     * Evalúa config/filesystems.php con estas variables (y ninguna otra de
     * almacenamiento), como lo haría el arranque de la aplicación.
     *
     * @param  array<string, string>  $variables
     * @return array<string, mixed>
     */
    private function configuracionCon(array $variables): array
    {
        foreach (self::VARIABLES as $nombre) {
            $this->fijarVariable($nombre, $variables[$nombre] ?? null);
        }

        return require config_path('filesystems.php');
    }

    private function token(): string
    {
        return $this->crearAdministrador()->createToken('prueba')->plainTextToken;
    }

    private function datosDeProducto(array $extra = []): array
    {
        return array_merge([
            'nombre' => 'Paracetamol 500 mg',
            'concentracion' => '500 mg',
            'laboratorio' => 'Medifarma',
            'presentacion' => 'Caja x 100 tabletas',
            'tipo' => 'Medicamento',
            'stock' => 120,
            'precio' => 0.50,
        ], $extra);
    }

    private function usarNube(): void
    {
        config(['filesystems.disco_imagenes_productos' => 'productos_nube']);
        Storage::fake('productos_nube', ['url' => self::CDN]);
        Storage::fake('public');
    }

    public function test_con_r2_completo_las_fotos_van_al_bucket_con_endpoint_de_la_cuenta(): void
    {
        $config = $this->configuracionCon([
            'R2_ACCESS_KEY_ID' => 'clave',
            'R2_SECRET_ACCESS_KEY' => 'secreto',
            'R2_BUCKET' => 'botica-fotos',
            'R2_ACCOUNT_ID' => 'abc123',
            'R2_PUBLIC_URL' => 'https://fotos.boticasanjuan.pe/',
        ]);

        $this->assertSame('productos_nube', $config['disco_imagenes_productos']);
        $disco = $config['disks']['productos_nube'];
        $this->assertSame('s3', $disco['driver']);
        $this->assertSame('botica-fotos', $disco['bucket']);
        $this->assertSame('auto', $disco['region']);
        $this->assertSame('https://abc123.r2.cloudflarestorage.com', $disco['endpoint']);
        $this->assertSame('https://fotos.boticasanjuan.pe', $disco['url']);
        $this->assertArrayNotHasKey('visibility', $disco, 'R2 rechaza ACL por objeto');
    }

    public function test_r2_sin_url_publica_sigue_en_el_disco_local(): void
    {
        $config = $this->configuracionCon(['R2_BUCKET' => 'botica-fotos', 'R2_ENDPOINT' => 'https://x.r2.cloudflarestorage.com']);

        $this->assertSame('public', $config['disco_imagenes_productos']);
    }

    public function test_con_aws_bucket_usa_s3_y_sin_variables_usa_public(): void
    {
        $conS3 = $this->configuracionCon(['AWS_BUCKET' => 'botica-s3', 'AWS_URL' => 'https://botica-s3.s3.amazonaws.com']);
        $this->assertSame('productos_nube', $conS3['disco_imagenes_productos']);
        $this->assertSame('botica-s3', $conS3['disks']['productos_nube']['bucket']);

        $sinNada = $this->configuracionCon([]);
        $this->assertSame('public', $sinNada['disco_imagenes_productos']);
    }

    public function test_en_la_nube_se_guarda_la_url_publica_absoluta_y_se_borra_al_reemplazar(): void
    {
        $this->usarNube();
        $token = $this->token();

        $creado = $this->withHeader('Authorization', "Bearer {$token}")
            ->post('/api/productos', $this->datosDeProducto(['imagen' => UploadedFile::fake()->image('caja.webp', 600, 600)]))
            ->assertCreated();

        $url = $creado->json('imagen');
        $this->assertStringStartsWith(self::CDN.'/productos/', $url);
        $rutaBucket = substr($url, strlen(self::CDN.'/'));
        Storage::disk('productos_nube')->assertExists($rutaBucket);
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nada debe caer en el disco efímero');

        $actualizado = $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/productos/{$creado->json('id')}", [
                '_method' => 'PUT',
                'imagen' => UploadedFile::fake()->image('nueva.jpg', 500, 500),
            ])
            ->assertOk();

        $nueva = substr($actualizado->json('imagen'), strlen(self::CDN.'/'));
        Storage::disk('productos_nube')->assertMissing($rutaBucket);
        Storage::disk('productos_nube')->assertExists($nueva);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post("/api/productos/{$creado->json('id')}", ['_method' => 'PUT', 'quitar_imagen' => '1'])
            ->assertOk()
            ->assertJsonPath('imagen', 'images/default_image.png');
        Storage::disk('productos_nube')->assertMissing($nueva);
    }

    public function test_en_local_se_guarda_la_ruta_storage(): void
    {
        config(['filesystems.disco_imagenes_productos' => 'public']);
        Storage::fake('public');

        $ruta = app(AlmacenImagenesProductos::class)->guardar(UploadedFile::fake()->image('caja.png', 100, 100));

        $this->assertStringStartsWith('storage/productos/', $ruta);
        Storage::disk('public')->assertExists(substr($ruta, strlen('storage/')));
    }

    public function test_nunca_borra_las_webp_versionadas_del_catalogo(): void
    {
        $this->usarNube();
        Storage::disk('public')->put('productos/03114.webp', 'webp-ibuprofeno');
        $producto = Producto::create($this->datosDeProducto(['imagen' => 'storage/productos/03114.webp']));

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->post("/api/productos/{$producto->id}", ['_method' => 'PUT', 'quitar_imagen' => '1'])
            ->assertOk();

        Storage::disk('public')->assertExists('productos/03114.webp');
    }

    public function test_nunca_borra_del_bucket_una_foto_del_catalogo(): void
    {
        $this->usarNube();
        Storage::disk('productos_nube')->put('productos/03114.webp', 'webp-ibuprofeno');
        $producto = Producto::create($this->datosDeProducto(['imagen' => self::CDN.'/productos/03114.webp']));

        $this->withHeader('Authorization', 'Bearer '.$this->token())
            ->post("/api/productos/{$producto->id}", ['_method' => 'PUT', 'quitar_imagen' => '1'])
            ->assertOk();

        Storage::disk('productos_nube')->assertExists('productos/03114.webp');
    }

    public function test_no_borra_urls_ajenas_ni_fuera_de_la_carpeta_de_productos(): void
    {
        $this->usarNube();
        Storage::disk('productos_nube')->put('otros/banner.webp', 'banner');
        $almacen = app(AlmacenImagenesProductos::class);

        $this->assertNull($almacen->rutaEnBucket('https://otro-cdn.test/productos/a.webp'));
        $this->assertNull($almacen->rutaEnBucket(self::CDN.'/otros/banner.webp'));
        $this->assertNull($almacen->rutaEnBucket(self::CDN.'/productos/../otros/banner.webp'));
        $this->assertSame('productos/a.webp', $almacen->rutaEnBucket(self::CDN.'/productos/a.webp'));

        $ajena = Producto::create($this->datosDeProducto(['imagen' => self::CDN.'/otros/banner.webp']));
        $almacen->eliminarSiHuerfana($ajena->imagen, $ajena->id);
        Storage::disk('productos_nube')->assertExists('otros/banner.webp');
    }

    public function test_no_borra_una_foto_que_usa_otro_producto(): void
    {
        $this->usarNube();
        Storage::disk('productos_nube')->put('productos/compartida.webp', 'x');
        $url = self::CDN.'/productos/compartida.webp';
        $uno = Producto::create($this->datosDeProducto(['imagen' => $url]));
        Producto::create($this->datosDeProducto(['nombre' => 'Otro', 'imagen' => $url]));

        app(AlmacenImagenesProductos::class)->eliminarSiHuerfana($url, $uno->id);

        Storage::disk('productos_nube')->assertExists('productos/compartida.webp');
    }
}
