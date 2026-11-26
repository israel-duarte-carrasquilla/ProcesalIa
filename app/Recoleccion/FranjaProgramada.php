<?php

namespace App\Recoleccion;

use Illuminate\Support\Facades\Cache;

/**
 * Franjas de la programación del recolector (Plan 2c). El hosting corre los crons cada 5 min y a
 * veces tarde: un evento a hora fija con `->cron()` se perdería en silencio si `schedule:run` no
 * corre justo en ese minuto. Cada evento se evalúa cada minuto y corre la PRIMERA vez que cae dentro
 * de su franja [hh:mm, hh:mm + MINUTOS) de Bogotá, una sola vez por franja (Cache::add).
 *
 * Va como el ÚLTIMO filtro del evento (después del interruptor y del día hábil): así la clave solo
 * se toma cuando el evento de verdad va a correr.
 */
final class FranjaProgramada
{
    public const ZONA = 'America/Bogota';

    public const MINUTOS = 10;

    /**
     * ¿Abre ahora la franja de $evento? true una sola vez por franja.
     *
     * @param  list<int>  $horas  horas de Bogotá
     */
    public static function abrir(string $evento, array $horas, int $minuto = 0): bool
    {
        $local = now()->setTimezone(self::ZONA);
        foreach ($horas as $h) {
            $inicio = $local->copy()->setTime($h, $minuto);
            if ($local->gte($inicio) && $local->lt($inicio->copy()->addMinutes(self::MINUTOS))) {
                return Cache::add("franja:{$evento}:".$inicio->format('Y-m-d H:i'), now()->getTimestamp(), now()->addDay());
            }
        }

        return false;
    }
}
