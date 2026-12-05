<?php

namespace App\Services\Catalogo\Imagenes;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Adaptador de respaldo hacia la API abierta (trial) de UPCitemdb.
 */
final class UpcItemDbAdapter implements FuenteImagenCodigoBarras
{
    private const ENDPOINT = 'https://api.upcitemdb.com/prod/trial/lookup';

    private const USER_AGENT = 'BoticaSanJuanCatalogo/1.0 (+https://boticasanjuan.pe)';

    private const TIMEOUT_CONEXION = 3;

    private const TIMEOUT_RESPUESTA = 6;

    public function nombre(): string
    {
        return 'upcitemdb';
    }

    public function buscarUrlImagen(string $codigoBarras): ?string
    {
        try {
            $respuesta = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ])
                ->connectTimeout(self::TIMEOUT_CONEXION)
                ->timeout(self::TIMEOUT_RESPUESTA)
                ->get(self::ENDPOINT, ['upc' => $codigoBarras]);
        } catch (Throwable $e) {
            Log::warning('Error HTTP consultando UPCitemdb', [
                'fuente' => $this->nombre(),
                'codigo_barras' => $codigoBarras,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($respuesta->status() === 429) {
            Log::warning('Límite de tasa alcanzado en UPCitemdb', [
                'codigo_barras' => $codigoBarras,
            ]);

            return null;
        }

        if (! $respuesta->successful()) {
            return null;
        }

        $datos = $respuesta->json();
        if (! is_array($datos) || ($datos['code'] ?? '') !== 'OK') {
            return null;
        }

        $items = $datos['items'] ?? null;
        if (! is_array($items) || $items === []) {
            return null;
        }

        $imagenes = $items[0]['images'] ?? null;
        if (! is_array($imagenes)) {
            return null;
        }

        foreach ($imagenes as $candidata) {
            if (is_string($candidata) && AdaptadorOpenFacts::esUrlImagenValida($candidata)) {
                return trim($candidata);
            }
        }

        return null;
    }
}
