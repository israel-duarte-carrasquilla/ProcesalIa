<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Publicación del portal vista por primera vez PARA UN CASO (una por fila nueva de
 * caso_publicacion: un estado que lista dos casos seguidos emite dos). Sale por la bandeja
 * novedades_pendientes después de confirmar.
 */
final class PublicacionNueva
{
    use Dispatchable;

    public function __construct(
        public readonly int $publicacionId,
        public readonly int $casoId,
    ) {}
}
