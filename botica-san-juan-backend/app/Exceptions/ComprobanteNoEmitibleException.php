<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * El comprobante pedido no puede emitirse con los datos del cliente: una
 * factura sin RUC o sin razón social, o una boleta de más de S/ 700 sin
 * documento. Es algo que el vendedor corrige en pantalla, y la venta no debe
 * registrarse hasta que lo haga.
 */
class ComprobanteNoEmitibleException extends RuntimeException
{
}
