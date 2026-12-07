<?php

namespace App\Services\Catalogo\Imagenes;

use GdImage;
use RuntimeException;

/**
 * Lleva cualquier foto de producto al estándar del catálogo: lienzo cuadrado
 * de 600×600 px, fondo blanco puro, la foto centrada sin deformar (se escala
 * para caber, nunca se recorta) y exportada como WebP con calidad 82.
 *
 * El panel ya estandariza en el navegador antes de enviar; esto es la
 * garantía del servidor para lo que llegue por otra vía (un navegador sin
 * canvas, la API directa, una versión vieja de la app de escritorio). Si lo
 * que llega ya cumple el estándar, se guarda tal cual: recomprimir un WebP con
 * pérdida solo le quitaría nitidez.
 */
final class EstandarizadorImagenProducto
{
    public const LADO = 600;

    public const CALIDAD = 82;

    /** Mismo tope que OptimizadorImagenProducto: ~64 MB de lienzo en GD. */
    public const PIXELES_MAXIMOS = 4096 * 4096;

    public static function disponible(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagewebp');
    }

    /**
     * @throws RuntimeException si no hay GD con WebP o la imagen no se puede leer.
     */
    public function estandarizar(string $binario): string
    {
        if (! self::disponible()) {
            throw new RuntimeException('PHP no tiene GD con soporte WebP.');
        }

        $medidas = @getimagesizefromstring($binario);
        if (! is_array($medidas) || $medidas[0] < 1 || $medidas[1] < 1) {
            throw new RuntimeException('El archivo no es una imagen legible.');
        }
        if ($medidas[0] * $medidas[1] > self::PIXELES_MAXIMOS) {
            throw new RuntimeException("La imagen es demasiado grande ({$medidas[0]}x{$medidas[1]} px).");
        }

        if (self::cumpleEstandar($binario, $medidas)) {
            return $binario;
        }

        set_error_handler(static fn (): bool => true);
        try {
            $original = imagecreatefromstring($binario);
        } finally {
            restore_error_handler();
        }
        if (! $original instanceof GdImage) {
            throw new RuntimeException('La imagen está corrupta o tiene un formato no soportado.');
        }

        $original = $this->enderezar($original, $binario, (int) ($medidas[2] ?? 0));

        try {
            $lienzo = $this->encuadrar($original);
        } finally {
            unset($original);
        }

        ob_start();
        $ok = @imagewebp($lienzo, null, self::CALIDAD);
        $webp = (string) ob_get_clean();
        unset($lienzo);

        if (! $ok || $webp === '') {
            throw new RuntimeException('No se pudo codificar la imagen a WebP.');
        }

        return $webp;
    }

    /**
     * Lo que ya llega como WebP de exactamente 600×600 se considera
     * estandarizado (es lo que produce el panel).
     *
     * @param  array<int|string, mixed>  $medidas
     */
    public static function cumpleEstandar(string $binario, array $medidas): bool
    {
        return (int) $medidas[0] === self::LADO
            && (int) $medidas[1] === self::LADO
            && substr($binario, 0, 4) === 'RIFF'
            && substr($binario, 8, 4) === 'WEBP';
    }

    /** Lienzo blanco de 600×600 con la foto centrada y escalada para caber. */
    private function encuadrar(GdImage $original): GdImage
    {
        $ancho = imagesx($original);
        $alto = imagesy($original);
        $escala = min(self::LADO / $ancho, self::LADO / $alto);
        $anchoDestino = max(1, (int) round($ancho * $escala));
        $altoDestino = max(1, (int) round($alto * $escala));

        $lienzo = imagecreatetruecolor(self::LADO, self::LADO);
        $blanco = imagecolorallocate($lienzo, 255, 255, 255);
        imagefilledrectangle($lienzo, 0, 0, self::LADO - 1, self::LADO - 1, $blanco);
        /* Con mezcla activada, las zonas transparentes de un PNG quedan sobre
           el blanco en lugar de volverse negras. */
        imagealphablending($lienzo, true);

        imagecopyresampled(
            $lienzo,
            $original,
            intdiv(self::LADO - $anchoDestino, 2),
            intdiv(self::LADO - $altoDestino, 2),
            0,
            0,
            $anchoDestino,
            $altoDestino,
            $ancho,
            $alto,
        );

        return $lienzo;
    }

    /**
     * Las fotos de celular guardan la rotación en EXIF en vez de girar los
     * píxeles. Sin exif (no está en todos los PHP locales) se dejan como vienen.
     */
    private function enderezar(GdImage $imagen, string $binario, int $tipo): GdImage
    {
        if ($tipo !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $imagen;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($binario));
        $orientacion = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $grados = match ($orientacion) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($grados === 0) {
            return $imagen;
        }

        $girada = imagerotate($imagen, $grados, 0);

        return $girada instanceof GdImage ? $girada : $imagen;
    }
}
