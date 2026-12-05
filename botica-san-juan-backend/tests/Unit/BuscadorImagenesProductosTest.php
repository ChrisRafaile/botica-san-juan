<?php

namespace Tests\Unit;

use App\Services\Catalogo\Imagenes\AdaptadorOpenFacts;
use App\Services\Catalogo\Imagenes\OptimizadorImagenProducto;
use App\Services\Catalogo\Imagenes\ValidadorCodigoBarras;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BuscadorImagenesProductosTest extends TestCase
{
    public function test_valida_codigos_ean8_gtin12_ean13_y_gtin14_con_digito_control(): void
    {
        $this->assertTrue(ValidadorCodigoBarras::esValido('96385074'));         // EAN-8
        $this->assertTrue(ValidadorCodigoBarras::esValido('036000291452'));     // UPC-A / GTIN-12
        $this->assertTrue(ValidadorCodigoBarras::esValido('7750831017649'));    // EAN-13
        $this->assertTrue(ValidadorCodigoBarras::esValido('10012345678902'));   // GTIN-14
        $this->assertSame('7750831017649', ValidadorCodigoBarras::normalizar('  7750831017649  '));
    }

    public function test_rechaza_codigos_invalidos_cortos_ceros_o_con_digito_erroneo(): void
    {
        $this->assertFalse(ValidadorCodigoBarras::esValido(null));
        $this->assertFalse(ValidadorCodigoBarras::esValido(''));
        $this->assertFalse(ValidadorCodigoBarras::esValido('12345'));
        $this->assertFalse(ValidadorCodigoBarras::esValido('7750831017640'));   // dígito verificador incorrecto
        $this->assertFalse(ValidadorCodigoBarras::esValido('0000000000000'));   // todos ceros
        $this->assertFalse(ValidadorCodigoBarras::esValido('775083101764A'));   // alfanumérico
        $this->assertNull(ValidadorCodigoBarras::normalizar('12345'));
    }

    public function test_filtra_urls_placeholder_y_vectores(): void
    {
        $this->assertTrue(AdaptadorOpenFacts::esUrlImagenValida('https://images.openfoodfacts.org/images/products/775/083/101/7649/front_es.4.400.jpg'));
        $this->assertFalse(AdaptadorOpenFacts::esUrlImagenValida('https://ejemplo.test/img/no-image-placeholder.png'));
        $this->assertFalse(AdaptadorOpenFacts::esUrlImagenValida('https://ejemplo.test/icons/producto.svg'));
        $this->assertFalse(AdaptadorOpenFacts::esUrlImagenValida('ftp://ejemplo.test/foto.jpg'));
        $this->assertFalse(AdaptadorOpenFacts::esUrlImagenValida(''));
    }

    public function test_redimensiona_a_maximo_600px_y_convierte_a_webp_menor_a_80kb(): void
    {
        $png = $this->generarPngConContenido(1200, 900);
        $resultado = (new OptimizadorImagenProducto())->optimizar($png);

        $this->assertSame(600, $resultado['ancho']);
        $this->assertSame(450, $resultado['alto']);
        $this->assertLessThan(80 * 1024, $resultado['bytes']);
        $this->assertSame('RIFF', substr($resultado['binario'], 0, 4));
        $this->assertSame('WEBP', substr($resultado['binario'], 8, 4));

        $info = @getimagesizefromstring($resultado['binario']);
        $this->assertIsArray($info);
        $this->assertSame(600, $info[0]);
        $this->assertSame(450, $info[1]);
        $this->assertSame(IMAGETYPE_WEBP, $info[2]);
    }

    public function test_no_agranda_imagenes_menores_a_600px(): void
    {
        $png = $this->generarPngConContenido(320, 240);
        $resultado = (new OptimizadorImagenProducto())->optimizar($png);

        $this->assertSame(320, $resultado['ancho']);
        $this->assertSame(240, $resultado['alto']);
        $this->assertLessThan(80 * 1024, $resultado['bytes']);
    }

    public function test_comprime_imagenes_con_alto_ruido_por_debajo_de_80kb(): void
    {
        $img = imagecreatetruecolor(800, 800);
        mt_srand(42);
        for ($y = 0; $y < 800; $y += 2) {
            for ($x = 0; $x < 800; $x += 2) {
                $color = imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
                imagefilledrectangle($img, $x, $y, $x + 1, $y + 1, $color);
            }
        }
        ob_start();
        imagepng($img);
        $binario = (string) ob_get_clean();

        $resultado = (new OptimizadorImagenProducto())->optimizar($binario);

        $this->assertLessThanOrEqual(600, $resultado['ancho']);
        $this->assertLessThanOrEqual(600, $resultado['alto']);
        $this->assertLessThan(80 * 1024, $resultado['bytes']);
        $this->assertSame('WEBP', substr($resultado['binario'], 8, 4));
    }

    public function test_rechaza_binarios_corruptos_html_diminutos_y_monocromos(): void
    {
        $optimizador = new OptimizadorImagenProducto();

        $casos = [
            'corrupto' => 'esto-no-es-una-imagen-valida-1234567890',
            'html' => '<!DOCTYPE html><html><body>404 Not Found</body></html>',
            'diminuta' => $this->generarPngConContenido(40, 40),
            'monocroma' => $this->generarPngSolido(300, 300),
        ];

        foreach ($casos as $nombre => $contenido) {
            try {
                $optimizador->optimizar($contenido);
                $this->fail("Debió rechazar el caso '{$nombre}'.");
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_rechaza_sin_decodificar_una_imagen_con_demasiados_pixeles(): void
    {
        /* Solo la cabecera de un PNG de 5000x5000: decodificarlo entero pediría
           ~100 MB a GD. Tiene que rechazarse antes, leyendo las dimensiones. */
        $ihdr = 'IHDR'.pack('NN', 5000, 5000)."\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

        $antes = memory_get_usage();
        try {
            (new OptimizadorImagenProducto())->optimizar($png);
            $this->fail('Debió rechazar la imagen por tamaño.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('5000x5000', $e->getMessage());
        }
        $this->assertLessThan(5 * 1024 * 1024, memory_get_usage() - $antes);
    }

    private function generarPngConContenido(int $ancho, int $alto): string
    {
        $img = imagecreatetruecolor($ancho, $alto);
        $fondo = imagecolorallocate($img, 245, 248, 252);
        $caja = imagecolorallocate($img, 24, 119, 182);
        $acento = imagecolorallocate($img, 220, 68, 55);
        imagefilledrectangle($img, 0, 0, $ancho, $alto, $fondo);
        imagefilledrectangle($img, (int) ($ancho * 0.15), (int) ($alto * 0.15), (int) ($ancho * 0.85), (int) ($alto * 0.85), $caja);
        imagefilledellipse($img, intdiv($ancho, 2), intdiv($alto, 2), (int) ($ancho * 0.35), (int) ($alto * 0.35), $acento);

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function generarPngSolido(int $ancho, int $alto): string
    {
        $img = imagecreatetruecolor($ancho, $alto);
        $blanco = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, $ancho, $alto, $blanco);

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }
}
