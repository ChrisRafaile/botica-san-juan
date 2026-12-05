<?php

declare(strict_types=1);

namespace App;

/**
 * Tipo de documento de identidad del receptor (Catálogo N° 06 SUNAT).
 * ---------------------------------------------------------------------------
 * EL CLIENTE EVENTUAL ES '0', NO '1' NI '6'
 *
 * Una boleta a un cliente sin identificar se declaraba como DNI '00000000'.
 * Eso afirma que el comprador tiene un DNI y que es ese: un dato falso en un
 * documento tributario. El catálogo tiene un código para este caso, '0'
 * (DOC.TRIB.NO.DOM.SIN.RUC, el que la SUNAT usa para «clientes varios»), y
 * con él el número deja de afirmar nada.
 *
 * La factura es la excepción que no admite excepciones: siempre a un RUC.
 */
final class Catalogo06
{
    public const SIN_DOCUMENTO = '0';
    public const DNI = '1';
    public const CARNET_EXTRANJERIA = '4';
    public const RUC = '6';

    /** Número que acompaña al tipo '0'. No identifica a nadie, y no lo pretende. */
    public const NUMERO_SIN_DOCUMENTO = '00000000';

    private const VALIDOS = ['0', '1', '4', '6', '7', 'A', 'B', 'C', 'D', 'E', '-'];

    /**
     * @param  string  $tipo           Lo que mandó el backend; '' si nada.
     * @param  string  $numDoc         Número ya recortado; '' si no hay.
     * @param  string  $tipoComprobante '01' factura, '03' boleta.
     */
    public static function normalizar(string $tipo, string $numDoc, string $tipoComprobante): string
    {
        $tipo = strtoupper(trim($tipo));

        if ($tipoComprobante === '01') {
            return self::RUC;
        }

        // Una boleta sin número es, por definición, a un cliente eventual,
        // diga lo que diga el tipo: un DNI sin número no existe.
        if ($numDoc === '') {
            return self::SIN_DOCUMENTO;
        }

        if (in_array($tipo, self::VALIDOS, true)) {
            return $tipo;
        }

        return match (true) {
            strlen($numDoc) === 11 && ctype_digit($numDoc) => self::RUC,
            strlen($numDoc) === 8 && ctype_digit($numDoc) => self::DNI,
            default => self::SIN_DOCUMENTO,
        };
    }
}
