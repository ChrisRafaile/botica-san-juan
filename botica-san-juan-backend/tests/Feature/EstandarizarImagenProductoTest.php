<?php

namespace Tests\Feature;

use App\Services\Catalogo\AlmacenImagenesProductos;
use App\Services\Catalogo\Imagenes\EstandarizadorImagenProducto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Toda foto de producto se guarda en el estándar del catálogo: 600×600 px,
 * fondo blanco, proporción intacta y WebP.
 */
class EstandarizarImagenProductoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! EstandarizadorImagenProducto::disponible()) {
            $this->markTestSkipped('Este PHP no tiene GD con WebP.');
        }
        config(['filesystems.disco_imagenes_productos' => 'public']);
        Storage::fake('public');
    }

    /** JPEG de 800×400 rojo: apaisado, para ver las franjas blancas. */
    private function jpegApaisado(): string
    {
        $imagen = imagecreatetruecolor(800, 400);
        imagefilledrectangle($imagen, 0, 0, 799, 399, imagecolorallocate($imagen, 200, 0, 0));
        ob_start();
        imagejpeg($imagen, null, 90);

        return (string) ob_get_clean();
    }

    public function test_una_foto_apaisada_queda_cuadrada_sobre_blanco_y_sin_deformar(): void
    {
        $webp = app(EstandarizadorImagenProducto::class)->estandarizar($this->jpegApaisado());

        $this->assertSame('RIFF', substr($webp, 0, 4));
        $this->assertSame('WEBP', substr($webp, 8, 4));

        $imagen = imagecreatefromstring($webp);
        $this->assertSame(600, imagesx($imagen));
        $this->assertSame(600, imagesy($imagen));

        /* 800×400 escala a 600×300: franjas blancas de 150 px arriba y abajo. */
        $arriba = imagecolorsforindex($imagen, imagecolorat($imagen, 300, 40));
        $centro = imagecolorsforindex($imagen, imagecolorat($imagen, 300, 300));
        $abajo = imagecolorsforindex($imagen, imagecolorat($imagen, 300, 560));
        foreach ([$arriba, $abajo] as $franja) {
            $this->assertGreaterThan(245, $franja['red']);
            $this->assertGreaterThan(245, $franja['green']);
            $this->assertGreaterThan(245, $franja['blue']);
        }
        $this->assertGreaterThan(150, $centro['red']);
        $this->assertLessThan(60, $centro['green']);
    }

    public function test_las_zonas_transparentes_de_un_png_quedan_blancas(): void
    {
        $imagen = imagecreatetruecolor(300, 300);
        imagesavealpha($imagen, true);
        imagealphablending($imagen, false);
        imagefilledrectangle($imagen, 0, 0, 299, 299, imagecolorallocatealpha($imagen, 0, 0, 0, 127));
        imagefilledrectangle($imagen, 100, 100, 199, 199, imagecolorallocate($imagen, 0, 0, 180));
        ob_start();
        imagepng($imagen);
        $png = (string) ob_get_clean();

        $resultado = imagecreatefromstring(app(EstandarizadorImagenProducto::class)->estandarizar($png));
        $esquina = imagecolorsforindex($resultado, imagecolorat($resultado, 10, 10));

        $this->assertGreaterThan(245, $esquina['red']);
        $this->assertGreaterThan(245, $esquina['blue']);
    }

    public function test_un_webp_que_ya_cumple_el_estandar_no_se_recomprime(): void
    {
        $estandarizador = app(EstandarizadorImagenProducto::class);
        $webp = $estandarizador->estandarizar($this->jpegApaisado());

        $this->assertSame($webp, $estandarizador->estandarizar($webp));
    }

    public function test_al_subir_un_jpg_se_guarda_como_webp_de_600(): void
    {
        $ruta = app(AlmacenImagenesProductos::class)->guardar(UploadedFile::fake()->image('caja.jpg', 1200, 900));

        $this->assertStringStartsWith('storage/productos/', $ruta);
        $this->assertStringEndsWith('.webp', $ruta);

        $guardado = Storage::disk('public')->get(substr($ruta, strlen('storage/')));
        $medidas = getimagesizefromstring($guardado);
        $this->assertSame([600, 600], [$medidas[0], $medidas[1]]);
        $this->assertSame('image/webp', $medidas['mime']);
    }

    public function test_crear_un_producto_por_la_api_guarda_la_foto_estandarizada(): void
    {
        $token = $this->crearAdministrador()->createToken('prueba')->plainTextToken;

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Accept', 'application/json')
            ->post('/api/productos', [
                'nombre' => 'Bloqueador solar FPS 50',
                'concentracion' => '120 ml',
                'laboratorio' => 'Genfar',
                'presentacion' => 'Frasco 120 ml',
                'tipo' => 'FRASCO',
                'stock' => 4,
                'precio' => 39.9,
                'imagen' => UploadedFile::fake()->image('foto-celular.png', 480, 900),
            ])
            ->assertCreated();

        $ruta = (string) $respuesta->json('imagen');
        $this->assertStringEndsWith('.webp', $ruta);
        $medidas = getimagesizefromstring(Storage::disk('public')->get(substr($ruta, strlen('storage/'))));
        $this->assertSame([600, 600], [$medidas[0], $medidas[1]]);
    }
}
