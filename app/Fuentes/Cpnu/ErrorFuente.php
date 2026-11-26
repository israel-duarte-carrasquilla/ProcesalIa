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

    /**
     * Falla de la fuente en sí (red, timeout o HTTP 5xx, como los 502 del gateway de CPNU), no
     * de un radicado en particular: las siguientes consultas probablemente también fallen.
     */
    public function esFallaDeFuente(): bool
    {
        return $this->tipo === self::RED
            || $this->tipo === 'timeout'
            || ($this->tipo === self::HTTP && $this->httpStatus !== null && $this->httpStatus >= 500);
    }
}
