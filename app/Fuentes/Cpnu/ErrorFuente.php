<?php

namespace App\Fuentes\Cpnu;

use RuntimeException;
use Throwable;

class ErrorFuente extends RuntimeException
{
    public const RED = 'red';

    public const HTTP = 'http';

    public const FORMATO = 'formato';

    /** CPNU respondió 403 o 429 (límite de peticiones). No se reintenta. */
    public const LIMITADO = 'limitado';

    public function __construct(
        public readonly string $tipo,
        string $mensaje,
        public readonly string $fuente = 'cpnu',
        ?Throwable $previo = null,
        // Estado HTTP de la respuesta, si la hubo (p. ej. 403/429: posible bloqueo).
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($mensaje, 0, $previo);
    }
}
