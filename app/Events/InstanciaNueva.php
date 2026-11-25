<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Se creó una instancia nueva (p. ej. el caso llegó a otro despacho judicial). Sale por la bandeja novedades_pendientes después de confirmar. */
final class InstanciaNueva
{
    use Dispatchable;

    public function __construct(public readonly int $instanciaId) {}
}
