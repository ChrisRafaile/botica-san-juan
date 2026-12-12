<?php

namespace App\Services\PagosMoviles;

/**
 * Lee el texto de una notificación de Yape o Plin y saca lo que importa al
 * cobrar: billetera, monto, quién pagó y el código de seguridad.
 *
 * POR QUÉ EXPRESIONES REGULARES Y NO UN FORMATO FIJO
 * Ni Yape ni Plin publican el formato de sus notificaciones, y cambia entre
 * versiones de la app y entre bancos (Plin vive dentro de la app de cada
 * banco). Cada dato se busca por separado y con variantes, en lugar de exigir
 * una frase exacta que deje de casar con la siguiente actualización.
 *
 * QUÉ SE DESCARTA A PROPÓSITO
 * - Lo que no tiene monto en soles: promociones, recordatorios, avisos de la app.
 * - Lo que no dice que el dinero LLEGÓ: «Yapeaste S/ 5 a…» es un pago que salió
 *   del celular, no uno que entró, y nunca debe ofrecerse para cobrar.
 *
 * Si la app cambia su redacción y deja de reconocerse, el webhook responde que
 * no la guardó y el POS sigue cobrando igual que antes: nada se bloquea.
 */
class LectorNotificacionPagoMovil
{
    /** Paquetes de Android cuya notificación es, sin más, de Yape. */
    private const PAQUETES_YAPE = ['com.bcp.innovacxion.yapeapp'];

    /** Frases que indican dinero recibido (no enviado). */
    private const RECIBIDO = '/\b(?:te\s+(?:envi[oó]|ha\s+enviado|yape[oó]|ha\s+yapeado|pline[oó]|ha\s+plineado|transfiri[oó]|ha\s+transferido)|recibiste|has\s+recibido|te\s+lleg[oó]|te\s+yapearon|te\s+plinearon)\b/iu';

    private const MONTO = '/S\/\.?\s*([0-9][0-9.,]*)/u';

    private const CODIGO = '/c[oó]d(?:igo|\.)?\s*(?:de\s+)?seguridad(?:\s+es)?\s*[:\-]?\s*([0-9]{3})(?![0-9])/iu';

    /** «NOMBRE te envió…», «NOMBRE te ha plineado…». */
    private const REMITENTE_ANTES = '/^(.+?)\s+te\s+(?:envi[oó]|ha\s+enviado|yape[oó]|ha\s+yapeado|pline[oó]|ha\s+plineado|transfiri[oó]|ha\s+transferido)\b/iu';

    /** «Recibiste un Plin de S/ 5.00 de NOMBRE», «…de NOMBRE por S/ 5.00». */
    private const REMITENTE_DESPUES = '/\bde\s+(?!S\/)([^\d\/.,:;!?]{2,}?)(?=\s+(?:por|con|el|a\s+las)\b|[.,:;!?]|$)/iu';

    /**
     * @return array{billetera:string, monto:float, remitente:?string, codigo_seguridad:?string}|null
     *         null cuando el aviso no es un pago recibido reconocible.
     */
    public function leer(?string $app, ?string $titulo, string $texto): ?array
    {
        $app    = mb_strtolower(trim((string) $app));
        $titulo = $this->normalizar((string) $titulo);
        $texto  = $this->normalizar($texto);
        $todo   = trim($titulo.' '.$texto);

        $billetera = $this->billetera($app, $todo);
        if ($billetera === null) {
            return null;
        }

        if (! preg_match(self::RECIBIDO, $todo)) {
            return null;
        }

        $monto = $this->monto($todo);
        if ($monto === null || $monto <= 0 || $monto >= 100000) {
            return null;
        }

        return [
            'billetera'        => $billetera,
            'monto'            => $monto,
            'remitente'        => $this->remitente($texto) ?? $this->remitente($todo),
            'codigo_seguridad' => preg_match(self::CODIGO, $todo, $m) ? $m[1] : null,
        ];
    }

    private function billetera(string $app, string $todo): ?string
    {
        /* Plin primero: un banco que integra Plin puede mencionar otras cosas,
           pero si el texto dice «Plin» o «plineó» el pago es de Plin. */
        if (preg_match('/\bplin|pline[oó]|plineado|plinearon/iu', $todo) || str_contains($app, 'plin')) {
            return 'plin';
        }

        if (in_array($app, self::PAQUETES_YAPE, true) || str_contains($app, 'yape')
            || preg_match('/\byape|yape[oó]|yapeado|yapearon/iu', $todo)) {
            return 'yape';
        }

        return null;
    }

    /**
     * Convierte «S/ 0.10», «S/. 25», «S/ 1,250.50» o «S/ 12,50» en número.
     */
    private function monto(string $todo): ?float
    {
        if (! preg_match(self::MONTO, $todo, $m)) {
            return null;
        }

        $crudo = rtrim($m[1], '.,');

        if (str_contains($crudo, ',') && str_contains($crudo, '.')) {
            /* El separador que aparece último es el decimal. */
            $decimal = strrpos($crudo, '.') > strrpos($crudo, ',') ? '.' : ',';
            $miles   = $decimal === '.' ? ',' : '.';
            $crudo   = str_replace([$miles, $decimal], ['', '.'], $crudo);
        } elseif (str_contains($crudo, ',')) {
            /* «12,50» es decimal; «1,250» son miles. */
            $crudo = preg_match('/,\d{1,2}$/', $crudo) ? str_replace(',', '.', $crudo) : str_replace(',', '', $crudo);
        } elseif (substr_count($crudo, '.') > 1 || preg_match('/\.\d{3}$/', $crudo)) {
            /* «1.250» o «1.250.000»: puntos de miles. */
            $crudo = str_replace('.', '', $crudo);
        }

        if (! is_numeric($crudo)) {
            return null;
        }

        return round((float) $crudo, 2);
    }

    private function remitente(string $texto): ?string
    {
        $sinMarca = preg_replace('/^(?:¡?yape!?|plin)\s*[:!\-]?\s*/iu', '', $texto) ?? $texto;

        $nombre = null;
        if (preg_match(self::REMITENTE_ANTES, $sinMarca, $m)) {
            $nombre = $m[1];
        } elseif (preg_match(self::REMITENTE_DESPUES, $sinMarca, $m)) {
            $nombre = $m[1];
        }

        if ($nombre === null) {
            return null;
        }

        $nombre = trim(preg_replace('/\s+/u', ' ', $nombre) ?? '', " \t.,:;!¡?¿-");

        /* Frases que no son un nombre: «Recibiste un pago», «Tu amigo», etc. */
        if ($nombre === '' || preg_match('/^(?:recibiste|has\s+recibido|confirmaci[oó]n|un\s+pago|pago)\b/iu', $nombre)) {
            return null;
        }

        return mb_substr($nombre, 0, 120);
    }

    private function normalizar(string $valor): string
    {
        /* Android usa a veces espacios duros o finos entre «S/» y el monto. */
        $valor = str_replace(["\u{00A0}", "\u{202F}", "\u{2009}"], ' ', $valor);

        return trim(preg_replace('/\s+/u', ' ', $valor) ?? '');
    }
}
