<?php

namespace App\Fuentes\Cpnu;

use RuntimeException;
use Throwable;

class ErrorFuente extends RuntimeException
{
    public const RED = 'red';

    public const HTTP = 'http';

    public const FORMATO = 'formato';

    public function __construct(
        public readonly string $tipo,
        string $mensaje,
        public readonly string $fuente = 'cpnu',
        ?Throwable $previo = null,
    ) {
        parent::__construct($mensaje, 0, $previo);
    }
}
