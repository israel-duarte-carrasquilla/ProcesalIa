<?php

namespace App\Recoleccion;

use App\Dominio\Calendario\CalendarioHabil;
use Carbon\CarbonInterface;

/**
 * Ventana en la que ProcesalIA puede enviar comunicaciones (decisión del dueño 2026-11-25):
 * día hábil de Colombia, de 07:00 (incluida) a 19:00 (excluida), hora de Bogotá.
 * Clase pura: no consulta base de datos ni configuración.
 */
final class HorarioComunicaciones
{
    public function __construct(
        private readonly string $zona = 'America/Bogota',
        private readonly int $desdeHora = 7,
        private readonly int $hastaHora = 19,
        private readonly CalendarioHabil $calendario = new CalendarioHabil,
    ) {}

    public function permitido(CarbonInterface $momento): bool
    {
        $local = $momento->copy()->setTimezone($this->zona);
        $hora = (int) $local->format('G');

        return $hora >= $this->desdeHora && $hora < $this->hastaHora && $this->calendario->esHabil($local);
    }
}
