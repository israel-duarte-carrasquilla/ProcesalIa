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
 * se toma cuando el evento de verdad va a correr. Si el comando falla, onFailure llama a liberar().
 */
final class FranjaProgramada
{
    public const ZONA = 'America/Bogota';

    public const MINUTOS = 10;

    private const PREFIJO_ABIERTA = 'franja-abierta:';

    /**
     * El comando falló (onFailure del evento): suelta la franja que abrió, para que un minuto
     * siguiente dentro de la misma franja lo reintente.
     */
    public static function liberar(string $evento): void
    {
        $clave = Cache::pull(self::PREFIJO_ABIERTA.$evento);
        if (is_string($clave)) {
            Cache::forget($clave);
        }
    }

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
                $clave = "franja:{$evento}:".$inicio->format('Y-m-d H:i');
                if (! Cache::add($clave, now()->getTimestamp(), now()->addDay())) {
                    return false;
                }
                Cache::put(self::PREFIJO_ABIERTA.$evento, $clave, now()->addHour());

                return true;
            }
        }

        return false;
    }
}
