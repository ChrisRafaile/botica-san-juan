<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * El RUC que pide el backend no es el del usuario SOL del firmante.
 *
 * Es un error de configuración, no del comprobante: la entrada HTTP lo trata
 * como cualquier otro fallo del firmante (500, `pendiente`), para que el
 * backend reintente cuando las variables estén al día en vez de dar por
 * rechazado un comprobante ya numerado.
 */
final class EmisorIncoherente extends RuntimeException
{
}
