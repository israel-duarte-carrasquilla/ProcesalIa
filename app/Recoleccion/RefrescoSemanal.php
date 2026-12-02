<?php

namespace App\Recoleccion;

use App\Models\Instancia;
use Carbon\CarbonInterface;

/**
 * Refresco semanal completo de una instancia en la revisión ligera (Plan 2c, Task 11): detalle,
 * sujetos y TODAS las actuaciones (no solo hasta la última conocida), para ver los autos que CPNU
 * registra tarde con una fecha vieja (no cambian fechaUltimaActuacion).
 *
 * Repartido en la semana por id: a cada instancia le toca el día (de Bogotá) id módulo 7, si no se
 * refrescó en las últimas HORAS_MINIMAS. Una sin refresco previo espera su día (no todas el día del
 * despliegue). Una atrasada más de DIAS_ATRASO (p. ej. su caso no se revisó su día) se refresca
 * en la siguiente revisión y vuelve a su día la semana siguiente.
 */
final class RefrescoSemanal
{
    public const HORAS_MINIMAS = 20;

    public const DIAS_ATRASO = 8;

    public static function toca(Instancia $instancia, ?CarbonInterface $momento = null): bool
    {
        $m = $momento ?? now();
        $ultimo = $instancia->refresco_completo_at;
        if ($ultimo !== null && $ultimo->lt($m->copy()->subDays(self::DIAS_ATRASO))) {
            return true;
        }
        $dia = $m->copy()->setTimezone((string) config('app.display_timezone', 'America/Bogota'))->dayOfWeek;
        if ((int) $instancia->id % 7 !== $dia) {
            return false;
        }

        return $ultimo === null || $ultimo->lt($m->copy()->subHours(self::HORAS_MINIMAS));
    }
}
