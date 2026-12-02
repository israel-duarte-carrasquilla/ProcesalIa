<?php

namespace App\Fuentes;

use Illuminate\Support\Facades\Cache;

/**
 * Pausa entre peticiones a una fuente compartida por todas las instancias del cliente y todos los
 * workers (Plan 2c, Task 11): la hora real de la última petición (también las que fallaron por
 * conexión o se reintentan) y la latencia media (media móvil 0,8 / 0,2) quedan en la caché, clave
 * "{fuente}-ritmo:peticion". Antes cada cliente pausaba solo entre sus propias peticiones, y hay un
 * cliente por caso: la primera petición de cada caso no esperaba. Un canal por fuente; la reserva del
 * turno es atómica (reservarMs()).
 */
final class PausaCompartida
{
    /** Segundos que se espera el lock de la reserva; si no llega, se reserva igual (mejor que trabarse). */
    public const ESPERA_LOCK_S = 1;

    public static function claveLock(string $fuente): string
    {
        return "{$fuente}-ritmo:lock";
    }

    /**
     * Reserva el turno de la próxima petición de forma atómica (Cache::lock de la fuente): el turno es
     * max(ahora, última + pausa) y queda anotado como la última petición, así dos workers a la vez no
     * pasan los dos la pausa. Devuelve los ms que hay que esperar hasta el turno.
     */
    public static function reservarMs(string $fuente, int $pausaMs): int
    {
        if ($pausaMs <= 0) {
            return 0;
        }
        $lock = Cache::lock(self::claveLock($fuente), 5);
        // Espera con el reloj real (no Lock::block, que mide con Carbon y no avanza con el reloj congelado).
        $hasta = microtime(true) + self::ESPERA_LOCK_S;
        while (! ($tengo = (bool) $lock->get()) && microtime(true) < $hasta) {
            usleep(20000);
        }
        try {
            $p = Cache::get(self::clave($fuente));
            $ahora = microtime(true);
            $ultima = is_array($p) && isset($p['ultima']) ? (float) $p['ultima'] : 0.0;
            $turno = max($ahora, $ultima + $pausaMs / 1000);
            Cache::put(self::clave($fuente), ['ultima' => $turno, 'latencia' => is_array($p) ? ($p['latencia'] ?? null) : null], now()->addDays(7));

            return (int) ceil(($turno - $ahora) * 1000);
        } finally {
            if ($tengo) {
                $lock->release();
            }
        }
    }

    public static function clave(string $fuente): string
    {
        return "{$fuente}-ritmo:peticion";
    }

    /** Milisegundos que faltan para que pasen $pausaMs desde la última petición (reloj real). */
    public static function esperaMs(string $fuente, int $pausaMs): int
    {
        if ($pausaMs <= 0) {
            return 0;
        }
        $p = Cache::get(self::clave($fuente));
        if (! is_array($p) || ! isset($p['ultima'])) {
            return 0;
        }
        $falta = (float) $p['ultima'] + $pausaMs / 1000 - microtime(true);

        return $falta > 0 ? (int) ceil($falta * 1000) : 0;
    }

    /** Reserva el turno (reservarMs()) y espera hasta él. */
    public static function esperar(string $fuente, int $pausaMs): void
    {
        $ms = self::reservarMs($fuente, $pausaMs);
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /**
     * Anota una petición terminada ahora (la pausa siguiente cuenta desde el fin, salvo que otro ya
     * haya reservado un turno posterior); con $latenciaMs (hubo respuesta), actualiza la media.
     */
    public static function registrar(string $fuente, ?int $latenciaMs): void
    {
        $p = Cache::get(self::clave($fuente));
        $previa = is_array($p) && isset($p['latencia']) ? (float) $p['latencia'] : null;
        $lat = $latenciaMs === null ? $previa : ($previa === null ? (float) $latenciaMs : 0.8 * $previa + 0.2 * $latenciaMs);
        $ultima = max(microtime(true), is_array($p) && isset($p['ultima']) ? (float) $p['ultima'] : 0.0);
        Cache::put(self::clave($fuente), ['ultima' => $ultima, 'latencia' => $lat], now()->addDays(7));
    }

    public static function latenciaMs(string $fuente): ?int
    {
        $p = Cache::get(self::clave($fuente));

        return is_array($p) && isset($p['latencia']) ? (int) round((float) $p['latencia']) : null;
    }
}
