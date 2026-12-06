<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * RUC válido en forma según la SUNAT.
 * ---------------------------------------------------------------------------
 * QUE SE COMPRUEBA
 *
 *  - once dígitos;
 *  - prefijo de contribuyente: 10 (persona natural, como el dueño de esta
 *    botica), 15 y 17 (personas naturales no domiciliadas o con otros
 *    regímenes), 16 (sucesiones indivisas) y 20 (personas jurídicas);
 *  - dígito verificador por módulo 11 con los pesos 5-4-3-2-7-6-5-4-3-2.
 *
 * POR QUE EL DIGITO VERIFICADOR
 *
 * Un RUC del emisor mal tecleado no falla al guardarlo: falla después, cuando
 * la SUNAT rechaza el primer comprobante ya numerado, o peor, cuando el
 * cliente escanea un QR que apunta a otro contribuyente. El dígito verificador
 * atrapa casi todos los errores de un dígito y las transposiciones, que son
 * los que se cometen al teclear.
 *
 * No se consulta el padrón de la SUNAT: un RUC bien formado puede estar de
 * baja. Eso exige un servicio externo y queda fuera de esta regla.
 */
class RucSunat implements ValidationRule
{
    public const PREFIJOS = ['10', '15', '16', '17', '20'];

    private const PESOS = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $ruc = is_scalar($value) ? (string) $value : '';

        if (! preg_match('/^\d{11}$/', $ruc)) {
            $fail('El RUC debe tener exactamente 11 dígitos.');

            return;
        }

        if (! in_array(substr($ruc, 0, 2), self::PREFIJOS, true)) {
            $fail('El RUC debe empezar por 10, 15, 16, 17 o 20.');

            return;
        }

        if (! self::digitoVerificadorCorrecto($ruc)) {
            $fail('El RUC no es válido: el dígito verificador no corresponde. Revisa que esté bien escrito.');
        }
    }

    /** Las tres comprobaciones a la vez, para quien no pasa por el validador. */
    public static function esValido(string $ruc): bool
    {
        return preg_match('/^\d{11}$/', $ruc) === 1
            && in_array(substr($ruc, 0, 2), self::PREFIJOS, true)
            && self::digitoVerificadorCorrecto($ruc);
    }

    /**
     * Módulo 11: suma ponderada de los diez primeros dígitos; el verificador
     * es 11 − (suma mod 11), con 10 → 0 y 11 → 1.
     */
    public static function digitoVerificadorCorrecto(string $ruc): bool
    {
        if (preg_match('/^\d{11}$/', $ruc) !== 1) {
            return false;
        }

        $suma = 0;
        foreach (self::PESOS as $i => $peso) {
            $suma += (int) $ruc[$i] * $peso;
        }

        $verificador = 11 - ($suma % 11);
        $verificador = match ($verificador) {
            10      => 0,
            11      => 1,
            default => $verificador,
        };

        return $verificador === (int) $ruc[10];
    }
}
