<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Actuación de CPNU vista por primera vez (nunca por una ya conocida). Sale por la bandeja
 * novedades_pendientes después de confirmar. esFijacionEstado permite a los listeners
 * filtrar las propias "Fijacion Estado".
 */
final class ActuacionNueva
{
    use Dispatchable;

    public function __construct(
        public readonly int $actuacionId,
        public readonly bool $esFijacionEstado = false,
    ) {}
}
