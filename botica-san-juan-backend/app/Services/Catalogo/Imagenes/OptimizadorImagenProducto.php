<?php

namespace App\Services\Catalogo\Imagenes;

use GdImage;
use Imagick;
use RuntimeException;
use Throwable;

/**
 * Valida, redimensiona (máximo 600x600 px) y comprime imágenes de producto a
 * formato WebP optimizado (< 80 KB) usando GD o Imagick.
 *
 * Descarta binarios corruptos, archivos no gráficos (HTML/SVG/JSON), imágenes
 * diminutas y lienzos de un solo color (placeholders vacíos).
 */
final class OptimizadorImagenProducto
{
    public const LADO_MAXIMO = 600;

    /** Estrictamente menor a 80 KB (81 920 bytes). */
    public const BYTES_MAXIMOS = 80 * 1024 - 1;

    /** Dimensiones mínimas para evitar iconos y placeholders diminutos. */
    public const LADO_MINIMO = 80;

    /** Tamaño máximo de descarga aceptado en memoria (10 MB). */
    public const BYTES_ENTRADA_MAXIMOS = 10 * 1024 * 1024;

    /**
     * Píxeles máximos que se aceptan decodificar. GD guarda ~4 bytes por
     * píxel: un JPEG de 10 MB puede abrir un lienzo de 300 MB y tumbar el
     * proceso. 4096x4096 son ~64 MB, holgado para una foto de producto.
     */
    public const PIXELES_MAXIMOS = 4096 * 4096;

    private const CALIDADES = [82, 74, 66, 58, 50, 42, 34, 26];

    private const LADOS_RESPALDO = [600, 480, 360, 280];

    /**
     * Convierte un binario de imagen (JPEG, PNG, GIF, WebP, etc.) a WebP <= 600x600 y < 80 KB.
     *
     * @return array{binario: string, ancho: int, alto: int, bytes: int}
     *
     * @throws RuntimeException si la imagen es corrupta, placeholder o no se puede optimizar.
     */
    public function optimizar(string $binario): array
    {
        $tamano = strlen($binario);
        if ($tamano === 0 || $tamano > self::BYTES_ENTRADA_MAXIMOS) {
            throw new RuntimeException('El archivo descargado está vacío o supera el tamaño máximo permitido.');
        }

        if ($this->pareceTextoOVector($binario)) {
            throw new RuntimeException('El contenido descargado no corresponde a una imagen raster válida.');
        }

        if (function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
            return $this->optimizarConGd($binario);
        }

        if (class_exists(Imagick::class)) {
            return $this->optimizarConImagick($binario);
        }

        throw new RuntimeException('No hay soporte GD (WebP) ni Imagick disponible en PHP.');
    }

    /**
     * @return array{binario: string, ancho: int, alto: int, bytes: int}
     */
    private function optimizarConGd(string $binario): array
    {
        /* Las dimensiones se leen de la cabecera, sin decodificar. */
        $medidas = @getimagesizefromstring($binario);
        if (is_array($medidas) && $medidas[0] * $medidas[1] > self::PIXELES_MAXIMOS) {
            throw new RuntimeException("La imagen es demasiado grande ({$medidas[0]}x{$medidas[1]} px) para procesarla.");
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

        /* Desde PHP 8 imagedestroy() no libera nada (y en 8.5 está obsoleta):
           la memoria de GD se suelta cuando el objeto deja de tener
           referencias. Por eso se descartan a mano el original y cada lienzo,
           pase lo que pase: en un lote de cien productos no se acumulan. */
        try {
            return $this->comprimirGd($original);
        } finally {
            unset($original);
        }
    }

    /**
     * @return array{binario: string, ancho: int, alto: int, bytes: int}
     */
    private function comprimirGd(GdImage $original): array
    {
        $anchoOriginal = imagesx($original);
        $altoOriginal = imagesy($original);

        if ($anchoOriginal < self::LADO_MINIMO || $altoOriginal < self::LADO_MINIMO) {
            throw new RuntimeException("La imagen es demasiado pequeña ({$anchoOriginal}x{$altoOriginal} px) y parece un placeholder.");
        }

        if ($this->esImagenMonocromaGd($original, $anchoOriginal, $altoOriginal)) {
            throw new RuntimeException('La imagen es de un solo color sólido y se descarta como placeholder.');
        }

        foreach (self::LADOS_RESPALDO as $ladoTope) {
            [$ancho, $alto] = $this->dimensionesProporcionales($anchoOriginal, $altoOriginal, $ladoTope);
            $lienzo = $this->redimensionarGd($original, $anchoOriginal, $altoOriginal, $ancho, $alto);

            try {
                foreach (self::CALIDADES as $calidad) {
                    $webp = $this->codificarWebpGd($lienzo, $calidad);
                    $bytes = strlen($webp);

                    if ($bytes <= self::BYTES_MAXIMOS && $this->esWebpValido($webp)) {
                        return [
                            'binario' => $webp,
                            'ancho' => $ancho,
                            'alto' => $alto,
                            'bytes' => $bytes,
                        ];
                    }
                }
            } finally {
                unset($lienzo);
            }
        }

        throw new RuntimeException('La imagen no se pudo comprimir por debajo de 80 KB en formato WebP.');
    }

    /**
     * @return array{binario: string, ancho: int, alto: int, bytes: int}
     */
    private function optimizarConImagick(string $binario): array
    {
        try {
            $imagick = new Imagick();
            $imagick->readImageBlob($binario);
            $imagick->setIteratorIndex(0);

            $anchoOriginal = $imagick->getImageWidth();
            $altoOriginal = $imagick->getImageHeight();

            if ($anchoOriginal < self::LADO_MINIMO || $altoOriginal < self::LADO_MINIMO) {
                throw new RuntimeException("La imagen es demasiado pequeña ({$anchoOriginal}x{$altoOriginal} px) y parece un placeholder.");
            }

            if ($imagick->getImageColors() <= 1) {
                throw new RuntimeException('La imagen es de un solo color sólido y se descarta como placeholder.');
            }

            foreach (self::LADOS_RESPALDO as $ladoTope) {
                [$ancho, $alto] = $this->dimensionesProporcionales($anchoOriginal, $altoOriginal, $ladoTope);
                $copia = clone $imagick;
                $copia->stripImage();
                if ($ancho !== $anchoOriginal || $alto !== $altoOriginal) {
                    $copia->thumbnailImage($ancho, $alto, true);
                }
                $copia->setImageFormat('webp');

                foreach (self::CALIDADES as $calidad) {
                    $copia->setImageCompressionQuality($calidad);
                    $webp = $copia->getImageBlob();
                    $bytes = strlen($webp);

                    if ($bytes <= self::BYTES_MAXIMOS && $this->esWebpValido($webp)) {
                        $copia->clear();
                        $imagick->clear();

                        return [
                            'binario' => $webp,
                            'ancho' => $ancho,
                            'alto' => $alto,
                            'bytes' => $bytes,
                        ];
                    }
                }
                $copia->clear();
            }

            $imagick->clear();
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('Error decodificando la imagen con Imagick: '.$e->getMessage(), 0, $e);
        }

        throw new RuntimeException('La imagen no se pudo comprimir por debajo de 80 KB en formato WebP.');
    }

    /**
     * Calcula dimensiones proporcionales sin superar $ladoTope y sin agrandar
     * imágenes más pequeñas.
     *
     * @return array{0: int, 1: int}
     */
    private function dimensionesProporcionales(int $ancho, int $alto, int $ladoTope): array
    {
        $mayor = max($ancho, $alto);
        if ($mayor <= $ladoTope) {
            return [$ancho, $alto];
        }

        $escala = $ladoTope / $mayor;

        return [
            max(1, (int) round($ancho * $escala)),
            max(1, (int) round($alto * $escala)),
        ];
    }

    private function redimensionarGd(GdImage $origen, int $anchoOrigen, int $altoOrigen, int $anchoDestino, int $altoDestino): GdImage
    {
        $lienzo = imagecreatetruecolor($anchoDestino, $altoDestino);
        imagealphablending($lienzo, false);
        imagesavealpha($lienzo, true);
        $transparente = imagecolorallocatealpha($lienzo, 0, 0, 0, 127);
        imagefilledrectangle($lienzo, 0, 0, $anchoDestino, $altoDestino, $transparente);

        imagecopyresampled(
            $lienzo,
            $origen,
            0,
            0,
            0,
            0,
            $anchoDestino,
            $altoDestino,
            $anchoOrigen,
            $altoOrigen,
        );

        return $lienzo;
    }

    private function codificarWebpGd(GdImage $lienzo, int $calidad): string
    {
        ob_start();
        $ok = @imagewebp($lienzo, null, $calidad);
        $salida = (string) ob_get_clean();

        if (! $ok || $salida === '') {
            throw new RuntimeException('No se pudo codificar la imagen a WebP.');
        }

        return $salida;
    }

    /**
     * Muestrea una cuadrícula 5x5 para detectar imágenes completamente vacías o
     * de un único color sólido (típico de placeholders rotos).
     */
    private function esImagenMonocromaGd(GdImage $imagen, int $ancho, int $alto): bool
    {
        $primero = null;

        for ($gx = 0; $gx < 5; $gx++) {
            $x = (int) floor(($gx + 0.5) * $ancho / 5);
            for ($gy = 0; $gy < 5; $gy++) {
                $y = (int) floor(($gy + 0.5) * $alto / 5);
                $indice = imagecolorat($imagen, min($x, $ancho - 1), min($y, $alto - 1));
                $rgba = imagecolorsforindex($imagen, $indice);
                $firma = $rgba['red'].','.$rgba['green'].','.$rgba['blue'].','.$rgba['alpha'];

                if ($primero === null) {
                    $primero = $firma;
                } elseif ($firma !== $primero) {
                    return false;
                }
            }
        }

        return true;
    }

    private function pareceTextoOVector(string $binario): bool
    {
        $inicio = ltrim(substr($binario, 0, 256));

        return str_starts_with($inicio, '<')
            || str_starts_with($inicio, '{')
            || str_starts_with($inicio, '[');
    }

    private function esWebpValido(string $binario): bool
    {
        return strlen($binario) >= 12
            && substr($binario, 0, 4) === 'RIFF'
            && substr($binario, 8, 4) === 'WEBP';
    }
}
