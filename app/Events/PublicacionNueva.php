<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Publicación del portal vista por primera vez PARA UN CASO (una por fila nueva de
 * caso_publicacion: un estado que lista dos casos seguidos emite dos). Sale por la bandeja
 * novedades_pendientes después de confirmar. cargaInicial: es la primera corrida del portal
 * para el caso (ninguna revisión anterior del portal sin error; el Plan 4 no avisará por ella).
 */
final class PublicacionNueva
{
    use Dispatchable;

    public function __construct(
        public readonly int $publicacionId,
        public readonly int $casoId,
        public readonly bool $cargaInicial = false,
    ) {}
}
