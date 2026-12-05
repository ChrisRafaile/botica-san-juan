<?php

namespace App\Services\Catalogo\Imagenes;

use App\Models\Producto;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Orquesta la búsqueda de imágenes por código de barras en fuentes abiertas,
 * la descarga y optimización a WebP (< 80 KB, máx. 600x600 px) y el guardado
 * en el disco configurado en `config('filesystems.default')`.
 */
class BuscadorImagenesProductos
{
    public const CARPETA = 'productos';

    private const USER_AGENT = 'BoticaSanJuanCatalogo/1.0 (+https://boticasanjuan.pe)';

    private const TIMEOUT_DESCARGA_CONEXION = 3;

    private const TIMEOUT_DESCARGA = 8;

    /** @var list<FuenteImagenCodigoBarras> */
    private array $fuentes;

    private OptimizadorImagenProducto $optimizador;

    /** Pausa respetuosa entre consultas HTTP externas (en milisegundos). */
    private int $pausaEntrePeticionesMs;

    private bool $huboPeticionExterna = false;

    /**
     * @param  list<FuenteImagenCodigoBarras>|null  $fuentes
     */
    public function __construct(
        ?array $fuentes = null,
        ?OptimizadorImagenProducto $optimizador = null,
        int $pausaEntrePeticionesMs = 400,
    ) {
        $this->fuentes = $fuentes ?? [
            new OpenFoodFactsAdapter(),
            new OpenProductsFactsAdapter(),
            new UpcItemDbAdapter(),
        ];
        $this->optimizador = $optimizador ?? new OptimizadorImagenProducto();
        $this->pausaEntrePeticionesMs = max(0, $pausaEntrePeticionesMs);
    }

    /**
     * Permite ajustar la pausa entre peticiones (p. ej. 0 ms en pruebas).
     */
    public function conPausaMs(int $milisegundos): self
    {
        $this->pausaEntrePeticionesMs = max(0, $milisegundos);

        return $this;
    }

    /**
     * Busca en las fuentes configuradas en orden, descarga la primera imagen
     * válida y la devuelve optimizada a WebP en memoria.
     *
     * @return array{fuente: string, url_origen: string, binario: string, ancho: int, alto: int, bytes: int}|null
     */
    public function buscarYOptimizar(string $codigoBarras): ?array
    {
        $codigo = ValidadorCodigoBarras::normalizar($codigoBarras);
        if ($codigo === null) {
            return null;
        }

        foreach ($this->fuentes as $fuente) {
            $this->respetarRateLimit();

            $url = $fuente->buscarUrlImagen($codigo);
            if ($url === null) {
                continue;
            }

            $binarioDescargado = $this->descargarImagen($url, $codigo, $fuente->nombre());
            if ($binarioDescargado === null) {
                continue;
            }

            try {
                $optimizada = $this->optimizador->optimizar($binarioDescargado);
            } catch (RuntimeException $e) {
                Log::info('Imagen descartada al optimizar', [
                    'fuente' => $fuente->nombre(),
                    'codigo_barras' => $codigo,
                    'url' => $url,
                    'motivo' => $e->getMessage(),
                ]);

                continue;
            }

            return [
                'fuente' => $fuente->nombre(),
                'url_origen' => $url,
                'binario' => $optimizada['binario'],
                'ancho' => $optimizada['ancho'],
                'alto' => $optimizada['alto'],
                'bytes' => $optimizada['bytes'],
            ];
        }

        return null;
    }

    /**
     * Guarda el binario WebP en `Storage::disk(config('filesystems.default'))`
     * bajo `productos/{codigo_barras}.webp` y devuelve el valor para `productos.imagen`.
     *
     * @return array{ruta_disco: string, valor_imagen: string}
     */
    public function guardarWebp(string $codigoBarras, string $binarioWebp): array
    {
        $disco = (string) config('filesystems.default', 'local');
        $rutaRelativa = self::CARPETA.'/'.$codigoBarras.'.webp';

        /* Sin 'visibility': Cloudflare R2 rechaza cabeceras x-amz-acl. */
        $guardado = Storage::disk($disco)->put($rutaRelativa, $binarioWebp);
        if (! $guardado) {
            throw new RuntimeException("No se pudo guardar {$rutaRelativa} en el disco '{$disco}'.");
        }

        return [
            'ruta_disco' => $rutaRelativa,
            'valor_imagen' => $this->resolverValorImagen($disco, $rutaRelativa),
        ];
    }

    /**
     * Flujo completo para un producto: busca, optimiza, guarda en Storage y
     * actualiza `productos.imagen` (salvo cuando `$dryRun` es true).
     *
     * @return array{encontrada: bool, fuente: ?string, ruta_disco: ?string, valor_imagen: ?string, bytes: int, ancho: int, alto: int}
     */
    public function enriquecerProducto(Producto $producto, bool $dryRun = false): array
    {
        $codigo = ValidadorCodigoBarras::normalizar($producto->codigo_barras);
        if ($codigo === null) {
            return $this->resultadoVacio();
        }

        $hallazgo = $this->buscarYOptimizar($codigo);
        if ($hallazgo === null) {
            return $this->resultadoVacio();
        }

        $rutaRelativa = self::CARPETA.'/'.$codigo.'.webp';
        $disco = (string) config('filesystems.default', 'local');

        if ($dryRun) {
            return [
                'encontrada' => true,
                'fuente' => $hallazgo['fuente'],
                'ruta_disco' => $rutaRelativa,
                'valor_imagen' => $this->resolverValorImagen($disco, $rutaRelativa),
                'bytes' => $hallazgo['bytes'],
                'ancho' => $hallazgo['ancho'],
                'alto' => $hallazgo['alto'],
            ];
        }

        $guardado = $this->guardarWebp($codigo, $hallazgo['binario']);
        Producto::query()
            ->whereKey($producto->id)
            ->update(['imagen' => $guardado['valor_imagen']]);

        return [
            'encontrada' => true,
            'fuente' => $hallazgo['fuente'],
            'ruta_disco' => $guardado['ruta_disco'],
            'valor_imagen' => $guardado['valor_imagen'],
            'bytes' => $hallazgo['bytes'],
            'ancho' => $hallazgo['ancho'],
            'alto' => $hallazgo['alto'],
        ];
    }

    private function descargarImagen(string $url, string $codigoBarras, string $fuente): ?string
    {
        try {
            $respuesta = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'image/webp,image/jpeg,image/png,image/*;q=0.8',
            ])
                ->connectTimeout(self::TIMEOUT_DESCARGA_CONEXION)
                ->timeout(self::TIMEOUT_DESCARGA)
                ->get($url);
        } catch (Throwable $e) {
            Log::warning('Error descargando imagen candidata', [
                'fuente' => $fuente,
                'codigo_barras' => $codigoBarras,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $respuesta->successful()) {
            return null;
        }

        $contentType = strtolower((string) $respuesta->header('Content-Type'));
        if ($contentType !== '' && (str_contains($contentType, 'text/') || str_contains($contentType, 'json') || str_contains($contentType, 'svg'))) {
            return null;
        }

        $cuerpo = $respuesta->body();

        return $cuerpo === '' ? null : $cuerpo;
    }

    private function resolverValorImagen(string $disco, string $rutaRelativa): string
    {
        $driver = (string) config("filesystems.disks.{$disco}.driver", '');

        if ($driver === 's3' || $disco === 's3' || $disco === 'productos_nube') {
            return Storage::disk($disco)->url($rutaRelativa);
        }

        return 'storage/'.$rutaRelativa;
    }

    private function respetarRateLimit(): void
    {
        if ($this->huboPeticionExterna && $this->pausaEntrePeticionesMs > 0) {
            usleep($this->pausaEntrePeticionesMs * 1000);
        }

        $this->huboPeticionExterna = true;
    }

    /**
     * @return array{encontrada: bool, fuente: ?string, ruta_disco: ?string, valor_imagen: ?string, bytes: int, ancho: int, alto: int}
     */
    private function resultadoVacio(): array
    {
        return [
            'encontrada' => false,
            'fuente' => null,
            'ruta_disco' => null,
            'valor_imagen' => null,
            'bytes' => 0,
            'ancho' => 0,
            'alto' => 0,
        ];
    }
}
