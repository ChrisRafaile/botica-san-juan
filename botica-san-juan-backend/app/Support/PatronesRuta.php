<?php

namespace App\Support;

/**
 * Patrones para los parámetros de ruta.
 *
 * POR QUÉ 18 DÍGITOS Y NO `whereNumber`
 * `whereNumber` solo exige dígitos, sin tope. Un id de 20 cifras pasaba la
 * ruta, llegaba a PostgreSQL como bigint y la consulta fallaba con
 * SQLSTATE 22003 (fuera de rango): la API respondía 500 en una ruta pública
 * en lugar de un 404. El mayor bigint tiene 19 cifras (9 223 372 036 854 775 807),
 * así que 18 cifras nunca desbordan y cubren cualquier id real.
 */
final class PatronesRuta
{
    public const ID = '[0-9]{1,18}';
}
