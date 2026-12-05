<?php

namespace App\Services\Catalogo\Imagenes;

/**
 * Valida códigos de barras comerciales estándar GS1:
 * EAN-8 (8 dígitos), UPC-A / GTIN-12 (12), EAN-13 / GTIN-13 (13) y GTIN-14 (14).
 *
 * Descarta códigos internos cortos, alfanuméricos, secuencias de ceros y
 * códigos con dígito verificador incorrecto antes de hacer llamadas HTTP.
 */
final class ValidadorCodigoBarras
{
    /** Longitudes estándar admitidas (EAN-8, UPC-A/GTIN-12, EAN-13, GTIN-14). */
    private const LONGITUDES_VALIDAS = [8, 12, 13, 14];

    /**
     * Normaliza quitando espacios externos y devuelve null si no es un código válido.
     */
    public static function normalizar(?string $codigo): ?string
    {
        $limpio = trim((string) $codigo);
        if ($limpio === '') {
            return null;
        }

        return self::esValido($limpio) ? $limpio : null;
    }

    /**
     * Comprueba formato numérico, longitud GS1 y dígito de control módulo 10.
     */
    public static function esValido(?string $codigo): bool
    {
        $limpio = trim((string) $codigo);

        if ($limpio === '' || ! ctype_digit($limpio)) {
            return false;
        }

        $longitud = strlen($limpio);
        if (! in_array($longitud, self::LONGITUDES_VALIDAS, true)) {
            return false;
        }

        if (trim($limpio, '0') === '') {
            return false;
        }

        return self::digitoVerificadorValido($limpio);
    }

    /**
     * Algoritmo GS1 módulo 10: pesos 3 y 1 alternados de derecha a izquierda
     * sobre los dígitos previos al último (dígito de control).
     */
    private static function digitoVerificadorValido(string $codigo): bool
    {
        $longitud = strlen($codigo);
        $suma = 0;

        for ($i = $longitud - 2, $posDesdeDerecha = 1; $i >= 0; $i--, $posDesdeDerecha++) {
            $peso = ($posDesdeDerecha % 2 === 1) ? 3 : 1;
            $suma += ((int) $codigo[$i]) * $peso;
        }

        $esperado = (10 - ($suma % 10)) % 10;

        return $esperado === (int) $codigo[$longitud - 1];
    }
}
