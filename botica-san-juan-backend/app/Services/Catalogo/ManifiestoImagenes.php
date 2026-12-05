<?php

namespace App\Services\Catalogo;

use InvalidArgumentException;

/**
 * Lee database/data/correspondencia_imagenes.json.
 *
 * Acepta el formato actual (`imagenes`, una entrada por archivo, sin IDs) y el
 * antiguo (`correspondencias` con `producto_id`), que es el que sigue
 * escribiendo scripts/extraer_imagenes_catalogo.py: del antiguo se ignora el
 * `producto_id` y se conserva lo que identifica al medicamento. Así volver a
 * ejecutar el extractor no rompe el arranque.
 */
final class ManifiestoImagenes
{
    public static function rutaPorDefecto(): string
    {
        return database_path('data/correspondencia_imagenes.json');
    }

    /**
     * @return list<array{archivo: string, nombre: string, concentracion: string, presentacion: string, titulo: string, laboratorios: list<string>, codigo_barras: ?string}>
     *
     * @throws InvalidArgumentException si falta el archivo o el formato no es reconocible
     */
    public static function cargar(string $ruta): array
    {
        if (! is_file($ruta)) {
            throw new InvalidArgumentException("No se encontró el archivo de correspondencias: {$ruta}");
        }

        $contenido = file_get_contents($ruta);
        $datos = is_string($contenido) ? json_decode($contenido, true) : null;
        $lista = is_array($datos) ? ($datos['imagenes'] ?? $datos['correspondencias'] ?? null) : null;
        if (! is_array($lista)) {
            throw new InvalidArgumentException("Formato inválido en {$ruta}: se esperaba la clave 'imagenes'.");
        }

        $porArchivo = [];
        foreach ($lista as $item) {
            if (! is_array($item)) {
                continue;
            }
            $archivo = basename(str_replace('\\', '/', trim((string) ($item['archivo'] ?? $item['imagen'] ?? ''))));
            if ($archivo === '' || $archivo === '.' || $archivo === '..') {
                continue;
            }

            $laboratorios = $item['laboratorios'] ?? (isset($item['laboratorio']) ? [$item['laboratorio']] : []);
            $entrada = $porArchivo[$archivo] ?? [
                'archivo' => $archivo,
                'nombre' => trim((string) ($item['nombre'] ?? '')),
                'concentracion' => trim((string) ($item['concentracion'] ?? '')),
                'presentacion' => trim((string) ($item['presentacion'] ?? '')),
                /* Título de la ficha de origen ("Clobetasol 0.05% Ungüento - Tubo 25 G"):
                   solo desempata, por forma y unidades del envase. */
                'titulo' => trim((string) ($item['fuente_titulo'] ?? '')),
                'laboratorios' => [],
                'codigo_barras' => isset($item['codigo_barras']) && trim((string) $item['codigo_barras']) !== ''
                    ? trim((string) $item['codigo_barras'])
                    : null,
            ];
            foreach ((array) $laboratorios as $lab) {
                $lab = trim((string) $lab);
                if ($lab !== '' && ! in_array($lab, $entrada['laboratorios'], true)) {
                    $entrada['laboratorios'][] = $lab;
                }
            }
            $porArchivo[$archivo] = $entrada;
        }

        return array_values($porArchivo);
    }
}
