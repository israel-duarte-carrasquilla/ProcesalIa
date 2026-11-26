<?php

declare(strict_types=1);

namespace App\Dominio\Calendario;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Días hábiles judiciales de Colombia: lunes a viernes que no son festivo.
 * La fecha se evalúa en America/Bogota.
 */
final class CalendarioHabil
{
    private const ZONA = 'America/Bogota';

    public function esHabil(DateTimeInterface $fecha): bool
    {
        $dia = $this->aBogota($fecha);

        if ((int) $dia->format('N') >= 6) {
            return false;
        }

        return ! in_array($dia->format('Y-m-d'), Festivos::delAnio((int) $dia->format('Y')), true);
    }

    /** Primer día hábil estrictamente posterior a la fecha (a las 00:00 de Bogotá). */
    public function siguienteHabil(DateTimeInterface $fecha): DateTimeImmutable
    {
        $dia = $this->aBogota($fecha)->setTime(0, 0);

        do {
            $dia = $dia->modify('+1 day');
        } while (! $this->esHabil($dia));

        return $dia;
    }

    /** Último día hábil estrictamente anterior a la fecha (a las 00:00 de Bogotá). */
    public function anteriorHabil(DateTimeInterface $fecha): DateTimeImmutable
    {
        $dia = $this->aBogota($fecha)->setTime(0, 0);

        do {
            $dia = $dia->modify('-1 day');
        } while (! $this->esHabil($dia));

        return $dia;
    }

    private function aBogota(DateTimeInterface $fecha): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($fecha)->setTimezone(new DateTimeZone(self::ZONA));
    }
}
