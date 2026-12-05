<?php

namespace App\Services\Catalogo\Imagenes;

/**
 * Contrato para fuentes abiertas de consulta de imágenes por código de barras.
 */
interface FuenteImagenCodigoBarras
{
    /** Identificador legible de la fuente (p. ej. open_food_facts). */
    public function nombre(): string;

    /**
     * Devuelve la mejor URL de imagen candidata para el código dado, o null si
     * no existe registro, la fuente falla o solo ofrece placeholders.
     */
    public function buscarUrlImagen(string $codigoBarras): ?string;
}
