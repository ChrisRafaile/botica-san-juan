<?php

declare(strict_types=1);

namespace App;

/**
 * Convierte un importe a su leyenda en letras, como la exige la SUNAT en el
 * comprobante: «SON CIENTO VEINTE CON 50/100 SOLES».
 * ---------------------------------------------------------------------------
 * Los centavos van en cifras sobre 100, que es la convención del catálogo de
 * leyendas (código 1000). El resto se escribe en palabras, en mayúsculas.
 */
final class MontoEnLetras
{
    private const UNIDADES = [
        '', 'UNO', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE',
        'DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISEIS', 'DIECISIETE',
        'DIECIOCHO', 'DIECINUEVE', 'VEINTE',
    ];

    private const DECENAS = [
        '', '', 'VEINTI', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA',
    ];

    private const CENTENAS = [
        '', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS',
        'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS',
    ];

    public static function convertir(float $monto, string $moneda = 'SOLES'): string
    {
        $entero = (int) floor($monto);
        $centavos = (int) round(($monto - $entero) * 100);

        // 1.995 -> 2.00 por redondeo de centavos.
        if ($centavos === 100) {
            $entero += 1;
            $centavos = 0;
        }

        $letras = $entero === 0 ? 'CERO' : trim(self::enteroALetras($entero));

        return sprintf('SON %s CON %02d/100 %s', $letras, $centavos, $moneda);
    }

    private static function enteroALetras(int $n): string
    {
        if ($n === 0) {
            return '';
        }

        if ($n < 0) {
            return 'MENOS '.self::enteroALetras(-$n);
        }

        $millones = intdiv($n, 1_000_000);
        $miles = intdiv($n % 1_000_000, 1000);
        $resto = $n % 1000;

        $texto = '';

        if ($millones > 0) {
            $texto .= $millones === 1 ? 'UN MILLON ' : self::enteroALetras($millones).' MILLONES ';
        }

        if ($miles > 0) {
            $texto .= $miles === 1 ? 'MIL ' : self::centenasALetras($miles).'MIL ';
        }

        if ($resto > 0) {
            $texto .= self::centenasALetras($resto);
        }

        return trim((string) preg_replace('/\s+/', ' ', $texto));
    }

    /** Convierte 1..999 y deja un espacio final para encadenar. */
    private static function centenasALetras(int $n): string
    {
        if ($n === 0) {
            return '';
        }

        if ($n === 100) {
            return 'CIEN ';
        }

        $c = intdiv($n, 100);
        $d = $n % 100;

        $texto = self::CENTENAS[$c] !== '' ? self::CENTENAS[$c].' ' : '';
        $texto .= self::decenasALetras($d);

        return $texto;
    }

    /** Convierte 0..99 y deja un espacio final. */
    private static function decenasALetras(int $n): string
    {
        if ($n === 0) {
            return '';
        }

        if ($n <= 20) {
            return self::UNIDADES[$n].' ';
        }

        $d = intdiv($n, 10);
        $u = $n % 10;

        if ($d === 2) {
            // VEINTIUNO, VEINTIDOS...
            return 'VEINTI'.self::UNIDADES[$u].' ';
        }

        $texto = self::DECENAS[$d];
        if ($u > 0) {
            $texto .= ' Y '.self::UNIDADES[$u];
        }

        return $texto.' ';
    }
}
