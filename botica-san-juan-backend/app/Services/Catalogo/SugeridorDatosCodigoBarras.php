<?php

namespace App\Services\Catalogo;

use App\Services\Catalogo\Imagenes\ValidadorCodigoBarras;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sugiere nombre y marca para un código de barras que aún no está en el
 * catálogo, consultando bases públicas: Open Food Facts, Open Beauty Facts y
 * Open Products Facts (en paralelo) y, si ninguna lo tiene, UPCitemdb.
 *
 * Solo se acepta una coincidencia EXACTA del código (salvo ceros a la
 * izquierda, que Open Facts añade al pasar de UPC-A a EAN-13). Es una
 * sugerencia: el panel la muestra editable y nada se guarda sin que la
 * persona pulse «Crear». Los resultados, también los vacíos, se recuerdan
 * para no repetir llamadas por el mismo código.
 *
 * La consulta la hace el servidor y no el navegador para no abrir la CSP de
 * la app de escritorio a dominios de terceros.
 */
final class SugeridorDatosCodigoBarras
{
    private const USER_AGENT = 'BoticaSanJuanCatalogo/1.0 (+https://boticasanjuan.pe)';

    private const TIMEOUT_CONEXION = 2;

    private const TIMEOUT_RESPUESTA = 4;

    private const FUENTES_OPEN_FACTS = [
        'open_food_facts' => 'https://world.openfoodfacts.org',
        'open_beauty_facts' => 'https://world.openbeautyfacts.org',
        'open_products_facts' => 'https://world.openproductsfacts.org',
    ];

    private const UPCITEMDB = 'https://api.upcitemdb.com/prod/trial/lookup';

    /**
     * @return array{encontrado: bool, codigo: string, nombre?: string, marca?: string|null, fuente?: string}
     */
    public function sugerir(string $codigo): array
    {
        $codigo = trim($codigo);
        $vacio = ['encontrado' => false, 'codigo' => $codigo];

        /* Códigos internos o mal leídos no existen en bases GS1: ni se consulta. */
        if (! ValidadorCodigoBarras::esValido($codigo)) {
            return $vacio;
        }

        $encontrada = Cache::get($this->clave($codigo));
        if (is_array($encontrada)) {
            return $encontrada;
        }

        $sugerencia = $this->consultarOpenFacts($codigo) ?? $this->consultarUpcItemDb($codigo);
        $resultado = $sugerencia === null
            ? $vacio
            : ['encontrado' => true, 'codigo' => $codigo, ...$sugerencia];

        Cache::put($this->clave($codigo), $resultado, $sugerencia === null ? now()->addDay() : now()->addDays(30));

        return $resultado;
    }

    private function clave(string $codigo): string
    {
        return 'sugerencia-codigo-barras:'.$codigo;
    }

    /** @return array{nombre: string, marca: string|null, fuente: string}|null */
    private function consultarOpenFacts(string $codigo): ?array
    {
        try {
            $respuestas = Http::pool(function (Pool $pool) use ($codigo) {
                foreach (self::FUENTES_OPEN_FACTS as $fuente => $base) {
                    $pool->as($fuente)
                        ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'])
                        ->connectTimeout(self::TIMEOUT_CONEXION)
                        ->timeout(self::TIMEOUT_RESPUESTA)
                        ->get($base.'/api/v2/product/'.rawurlencode($codigo).'.json', [
                            'fields' => 'code,product_name,product_name_es,brands',
                        ]);
                }
            });
        } catch (Throwable $e) {
            Log::warning('Error consultando Open Facts para sugerir un producto', ['error' => $e->getMessage()]);

            return null;
        }

        /* Se respeta el orden de las fuentes, no el de llegada. */
        foreach (array_keys(self::FUENTES_OPEN_FACTS) as $fuente) {
            $respuesta = $respuestas[$fuente] ?? null;
            if (! $respuesta instanceof Response || ! $respuesta->successful()) {
                continue;
            }

            $datos = $respuesta->json();
            $producto = is_array($datos) && (int) ($datos['status'] ?? 0) === 1 ? ($datos['product'] ?? null) : null;
            if (! is_array($producto) || ! self::mismoCodigo($codigo, (string) ($datos['code'] ?? $producto['code'] ?? ''))) {
                continue;
            }

            $nombre = self::limpiar($producto['product_name_es'] ?? null) ?? self::limpiar($producto['product_name'] ?? null);
            if ($nombre === null) {
                continue;
            }

            $marca = self::limpiar(explode(',', (string) ($producto['brands'] ?? ''))[0] ?? null);

            return ['nombre' => $nombre, 'marca' => $marca, 'fuente' => $fuente];
        }

        return null;
    }

    /** @return array{nombre: string, marca: string|null, fuente: string}|null */
    private function consultarUpcItemDb(string $codigo): ?array
    {
        try {
            $respuesta = Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'])
                ->connectTimeout(self::TIMEOUT_CONEXION)
                ->timeout(self::TIMEOUT_RESPUESTA)
                ->get(self::UPCITEMDB, ['upc' => $codigo]);
        } catch (Throwable $e) {
            Log::warning('Error consultando UPCitemdb para sugerir un producto', ['error' => $e->getMessage()]);

            return null;
        }

        $datos = $respuesta->successful() ? $respuesta->json() : null;
        if (! is_array($datos) || ($datos['code'] ?? '') !== 'OK') {
            return null;
        }

        foreach ((array) ($datos['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $codigos = array_filter([(string) ($item['ean'] ?? ''), (string) ($item['upc'] ?? '')]);
            $coincide = array_filter($codigos, fn (string $c) => self::mismoCodigo($codigo, $c)) !== [];
            $nombre = self::limpiar($item['title'] ?? null);
            if ($coincide && $nombre !== null) {
                return ['nombre' => $nombre, 'marca' => self::limpiar($item['brand'] ?? null), 'fuente' => 'upcitemdb'];
            }
        }

        return null;
    }

    private static function mismoCodigo(string $pedido, string $devuelto): bool
    {
        $devuelto = trim($devuelto);

        return $devuelto !== '' && ltrim($pedido, '0') === ltrim($devuelto, '0');
    }

    private static function limpiar(mixed $texto): ?string
    {
        if (! is_string($texto)) {
            return null;
        }
        $limpio = trim((string) preg_replace('/\s+/u', ' ', strip_tags($texto)));

        return $limpio === '' ? null : mb_substr($limpio, 0, 255);
    }
}
