<?php

namespace App\Services\Catalogo;

use App\Models\Producto;
use App\Services\Catalogo\Imagenes\EstandarizadorImagenProducto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Guarda y borra las fotos de producto que se suben desde el panel.
 *
 * Qué se guarda en `productos.imagen`:
 *  - Con bucket (R2/S3): la URL pública absoluta, p. ej.
 *    https://fotos.boticasanjuan.pe/productos/abc.webp. Así la ruta no depende
 *    del disco efímero de Render ni del origen de la API.
 *  - Sin bucket: `storage/productos/abc.webp`, como siempre, servida por el
 *    enlace public/storage.
 *
 * El borrado es deliberadamente desconfiado: solo borra lo que este sistema
 * subió y nadie más usa. Nunca toca las fotos versionadas del catálogo (están
 * en git y en la imagen Docker; borrarlas en local rompería el repositorio) ni
 * URLs de terceros que alguien haya pegado.
 */
class AlmacenImagenesProductos
{
    public const CARPETA = 'productos';

    /** @var array<string, true>|null */
    private static ?array $versionadas = null;

    public function disco(): string
    {
        return (string) config('filesystems.disco_imagenes_productos', 'public');
    }

    public function enNube(): bool
    {
        return $this->disco() !== 'public';
    }

    /**
     * Guarda la foto y devuelve el valor que va en `productos.imagen`.
     *
     * Antes de guardarla la lleva al estándar del catálogo (600×600, fondo
     * blanco, WebP). Si este PHP no tiene GD con WebP, o la imagen no se deja
     * procesar, se guarda el original: una foto sin estandarizar es mejor que
     * un producto que no se puede guardar.
     */
    public function guardar(UploadedFile $archivo): string
    {
        $ruta = $this->guardarEstandarizada($archivo) ?? $archivo->store(self::CARPETA, $this->disco());
        if (! is_string($ruta) || $ruta === '') {
            throw new RuntimeException('No se pudo guardar la imagen del producto.');
        }

        return $this->enNube()
            ? Storage::disk($this->disco())->url($ruta)
            : 'storage/'.$ruta;
    }

    /** Ruta en el disco de la versión estandarizada, o null si no se pudo. */
    private function guardarEstandarizada(UploadedFile $archivo): ?string
    {
        $binario = @file_get_contents($archivo->getRealPath());
        if (! is_string($binario) || $binario === '') {
            return null;
        }

        try {
            $webp = app(EstandarizadorImagenProducto::class)->estandarizar($binario);
        } catch (RuntimeException $e) {
            Log::warning('No se pudo estandarizar la foto del producto; se guarda el original.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $ruta = self::CARPETA.'/'.Str::random(40).'.webp';

        return Storage::disk($this->disco())->put($ruta, $webp) ? $ruta : null;
    }

    /**
     * Borra la foto anterior de un producto si nadie más la usa y si es una
     * subida propia (local o del bucket configurado).
     */
    public function eliminarSiHuerfana(?string $imagen, int $productoId): void
    {
        $imagen = trim((string) $imagen);
        if ($imagen === '') {
            return;
        }

        $compartida = Producto::query()
            ->whereKeyNot($productoId)
            ->where('imagen', $imagen)
            ->exists();
        if ($compartida) {
            return;
        }

        $relativa = ltrim($imagen, '/');
        if (str_starts_with($relativa, 'storage/')) {
            $enDisco = substr($relativa, strlen('storage/'));
            if (str_contains($enDisco, '..') || ! str_starts_with($enDisco, self::CARPETA.'/') || self::esVersionada($enDisco)) {
                return;
            }
            Storage::disk('public')->delete($enDisco);

            return;
        }

        $enBucket = $this->rutaEnBucket($imagen);
        /* Las fotos del catálogo también viven en el bucket y las administra
           catalogo:poblar-imagenes: reemplazarlas en un producto no las borra. */
        if ($enBucket !== null && ! self::esVersionada($enBucket)) {
            Storage::disk($this->disco())->delete($enBucket);
        }
    }

    /**
     * Ruta dentro del bucket si la URL es una subida nuestra a la carpeta de
     * productos; null para cualquier otra URL (otro dominio, otra carpeta).
     */
    public function rutaEnBucket(string $url): ?string
    {
        if (! $this->enNube() || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $base = $this->urlBaseBucket();
        if ($base === '' || ! str_starts_with($url, $base)) {
            return null;
        }

        $ruta = rawurldecode(substr($url, strlen($base)));
        if (str_contains($ruta, '..') || ! str_starts_with($ruta, self::CARPETA.'/')) {
            return null;
        }

        return $ruta;
    }

    /** Prefijo que el disco antepone a sus rutas, terminado en "/". */
    private function urlBaseBucket(): string
    {
        $marca = self::CARPETA.'/__marca__';
        $url = Storage::disk($this->disco())->url($marca);

        return str_ends_with($url, $marca) ? substr($url, 0, -strlen(self::CARPETA.'/__marca__')) : '';
    }

    /**
     * ¿Es una de las fotos del catálogo que viajan en git? Si el manifiesto no
     * se puede leer responde que sí: ante la duda, no se borra nada local.
     */
    public static function esVersionada(string $rutaEnDisco): bool
    {
        if (self::$versionadas === null) {
            try {
                $entradas = ManifiestoImagenes::cargar(ManifiestoImagenes::rutaPorDefecto());
            } catch (InvalidArgumentException) {
                return true;
            }
            self::$versionadas = [];
            foreach ($entradas as $entrada) {
                self::$versionadas[self::CARPETA.'/'.$entrada['archivo']] = true;
            }
        }

        return isset(self::$versionadas[ltrim($rutaEnDisco, '/')]);
    }
}
