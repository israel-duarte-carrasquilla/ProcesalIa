<?php

namespace App\Recoleccion;

use App\Models\DespachoPortal;

/**
 * Juzgado (nombre de CPNU, o el de su fila del directorio si se vinculó por código) con
 * instancias seguidas hoy, su fila del directorio si la hay, y su código de 12 dígitos si se
 * conoce (el de la fila o el único código real de sus instancias).
 */
final class DespachoPendiente
{
    public function __construct(
        public readonly string $despacho_nombre,
        public readonly ?DespachoPortal $portal,
        public readonly ?string $codigo = null,
        // Sin código real: el único código provisional (juzgado de radicación) de sus instancias.
        // Solo sirve para generar candidatos; nunca se guarda ni vincula.
        public readonly ?string $codigoProvisional = null,
        // Solo viene del juzgado confirmado al registrar casos (Task 9), sin fila del directorio:
        // GeneradorPrefijos crea su fila únicamente si confirma un prefijo.
        public readonly bool $soloConfirmado = false,
    ) {}

    public function tienePrefijo(): bool
    {
        return trim((string) $this->portal?->prefijo_portal) !== '';
    }

    /** Sin prefijo y marcado como imposible (títulos sin nombre): por radicado en cada corrida. */
    public function sinPrefijoPosible(): bool
    {
        return ! $this->tienePrefijo() && (bool) $this->portal?->sin_prefijo_posible;
    }
}
