<?php

namespace App\Recoleccion;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Tandas de procesalia:generar-prefijos (06:20 a fuentes.catalogo.generar_prefijos_hasta, Bogotá).
 *
 * El hosting dispara el cron cada 5 min y ese disparo corre schedule:run cada minuto hasta que todo
 * termina (scripts/cron-cada-minuto.sh). Una sola corrida de 06:20 a 06:50 dejaba vivo el disparo de
 * las 06:20, y los de 06:25-06:45 salían sin correr nada (candado): sin sonda de fuentes ni
 * novedades por ~25 min. Ahora cada tanda empieza en los primeros MARGEN_MIN minutos de un disparo
 * y termina en su minuto 4 (antes del siguiente), con el tope diario de búsquedas repartido.
 */
final class TandaPrefijos
{
    public const DESDE = '06:20';

    /** Minutos de margen para empezar una tanda si el cron llega tarde. */
    public const MARGEN_MIN = 2;

    private static function local(?CarbonInterface $momento): Carbon
    {
        return Carbon::instance($momento ?? now())->setTimezone(FranjaProgramada::ZONA);
    }

    private static function limite(Carbon $local): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', (string) config('fuentes.catalogo.generar_prefijos_hasta', '06:50')));

        return $local->copy()->setTime($h, $m);
    }

    private static function desde(Carbon $local): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', self::DESDE));

        return $local->copy()->setTime($h, $m);
    }

    /** ¿Empieza ahora una tanda? (dentro de la franja y en los primeros minutos de un disparo de 5 min) */
    public static function toca(?CarbonInterface $momento = null): bool
    {
        $l = self::local($momento)->startOfMinute();

        return $l->gte(self::desde($l)) && $l->copy()->addMinute()->lt(self::limite($l)) && $l->minute % 5 <= self::MARGEN_MIN;
    }

    /** Fin de la tanda que empieza en $momento: minuto 4 de su disparo, nunca después del límite. */
    public static function hasta(?CarbonInterface $momento = null): Carbon
    {
        $l = self::local($momento)->startOfMinute();
        $fin = $l->copy()->subMinutes($l->minute % 5)->addMinutes(4);

        return $fin->min(self::limite($l));
    }

    /** Tandas en la franja (una por disparo de 5 min). */
    public static function cantidad(): int
    {
        $l = self::local(null);

        return max(1, intdiv((int) self::desde($l)->diffInMinutes(self::limite($l), true), 5));
    }

    /** Tope de búsquedas por tanda: el tope diario repartido entre las tandas. */
    public static function maxBusquedas(): int
    {
        return (int) ceil((int) config('fuentes.catalogo.generar_prefijos_max_busquedas', 300) / self::cantidad());
    }
}
