<?php

namespace App\Services\Catalogo\Imagenes;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Base compartida para las instancias de la familia Open Facts
 * (Open Food Facts, Open Products Facts), que exponen el mismo esquema v2.
 */
abstract class AdaptadorOpenFacts implements FuenteImagenCodigoBarras
{
    protected const USER_AGENT = 'BoticaSanJuanCatalogo/1.0 (+https://boticasanjuan.pe)';

    protected const TIMEOUT_CONEXION = 3;

    protected const TIMEOUT_RESPUESTA = 6;

    abstract protected function urlBase(): string;

    public function buscarUrlImagen(string $codigoBarras): ?string
    {
        $url = rtrim($this->urlBase(), '/').'/api/v2/product/'.rawurlencode($codigoBarras).'.json';

        try {
            $respuesta = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ])
                ->connectTimeout(self::TIMEOUT_CONEXION)
                ->timeout(self::TIMEOUT_RESPUESTA)
                ->get($url, [
                    'fields' => 'image_front_url,image_url,selected_images',
                ]);
        } catch (Throwable $e) {
            Log::warning('Error HTTP consultando fuente de imágenes', [
                'fuente' => $this->nombre(),
                'codigo_barras' => $codigoBarras,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $respuesta->successful()) {
            return null;
        }

        $datos = $respuesta->json();
        if (! is_array($datos) || (int) ($datos['status'] ?? 0) !== 1 || ! is_array($datos['product'] ?? null)) {
            return null;
        }

        $producto = $datos['product'];
        $candidatas = [
            $producto['image_front_url'] ?? null,
            $producto['selected_images']['front']['display']['es'] ?? null,
            $producto['selected_images']['front']['display']['en'] ?? null,
        ];

        $displays = $producto['selected_images']['front']['display'] ?? null;
        if (is_array($displays)) {
            foreach ($displays as $urlDisplay) {
                $candidatas[] = $urlDisplay;
            }
        }

        $candidatas[] = $producto['image_url'] ?? null;

        foreach ($candidatas as $candidata) {
            if (is_string($candidata) && self::esUrlImagenValida($candidata)) {
                return trim($candidata);
            }
        }

        return null;
    }

    /**
     * Verifica que la URL sea HTTP(S) y no apunte a un placeholder o icono obvio.
     */
    public static function esUrlImagenValida(string $url): bool
    {
        $limpia = trim($url);
        if ($limpia === '' || ! preg_match('#^https?://#i', $limpia)) {
            return false;
        }

        $ruta = strtolower((string) (parse_url($limpia, PHP_URL_PATH) ?? ''));
        if (str_ends_with($ruta, '.svg')) {
            return false;
        }

        $enMinusculas = strtolower($limpia);
        foreach ([
            'placeholder',
            'no-image',
            'no_image',
            'noimage',
            'not-found',
            'not_found',
            'notfound',
            'default_image',
            'default-image',
            'missing',
            'coming-soon',
            'coming_soon',
            'unavailable',
            '/icons/',
            'invalid.',
        ] as $patron) {
            if (str_contains($enMinusculas, $patron)) {
                return false;
            }
        }

        return true;
    }
}
