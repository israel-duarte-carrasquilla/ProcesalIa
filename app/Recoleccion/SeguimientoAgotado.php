<?php

namespace App\Recoleccion;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Un lote de seguimiento se abandona: su fuente siguió bloqueada (incidente o enfriamiento de
 * CPNU) durante PlanificadorRecoleccion::HORAS_SEGUIMIENTO desde el despacho original. Se
 * informa con report(), que lo deja como warning (solo conteos, nunca radicados).
 */
final class SeguimientoAgotado extends RuntimeException
{
    public function __construct(public readonly string $fuente, public readonly int $casos)
    {
        parent::__construct("Seguimiento de {$fuente} abandonado: {$casos} caso(s) sin consultar tras "
            .PlanificadorRecoleccion::HORAS_SEGUIMIENTO.' h desde el despacho del lote.');
    }

    public function report(): void
    {
        Log::warning($this->getMessage(), ['fuente' => $this->fuente, 'casos' => $this->casos]);
    }
}
