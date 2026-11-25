<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * La fecha de fijación de una actuación ya conocida pasó de null a una fecha o de una fecha a
 * otra (spec 6.5: webhook actuacion.actualizada). Fechas 'Y-m-d' de Bogotá.
 */
final class ActuacionActualizada
{
    use Dispatchable;

    public function __construct(
        public readonly int $actuacionId,
        public readonly ?string $fechaAnterior,
        public readonly string $fechaNueva,
    ) {}
}
