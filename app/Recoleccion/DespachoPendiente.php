<?php

namespace App\Recoleccion;

use App\Models\DespachoPortal;

/** Juzgado (nombre de CPNU) con instancias seguidas hoy y su fila del directorio, si la hay. */
final class DespachoPendiente
{
    public function __construct(
        public readonly string $despacho_nombre,
        public readonly ?DespachoPortal $portal,
    ) {}

    public function tienePrefijo(): bool
    {
        return trim((string) $this->portal?->prefijo_portal) !== '';
    }
}
