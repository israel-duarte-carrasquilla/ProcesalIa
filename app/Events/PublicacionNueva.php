<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Publicación del portal vista por primera vez. Se emite después de confirmar la transacción. */
final class PublicacionNueva
{
    use Dispatchable;

    public function __construct(public readonly int $publicacionId) {}
}
