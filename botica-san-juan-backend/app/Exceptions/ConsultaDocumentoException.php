<?php

namespace App\Exceptions;

use RuntimeException;

/** Fallo de la consulta de DNI/RUC; el código es el estado HTTP que se responde. */
class ConsultaDocumentoException extends RuntimeException
{
}
