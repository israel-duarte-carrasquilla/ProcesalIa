<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Actuación de CPNU vista por primera vez (nunca por una ya conocida). Se emite después de confirmar la transacción. */
final class ActuacionNueva
{
    use Dispatchable;

    public function __construct(public readonly int $actuacionId) {}
}
