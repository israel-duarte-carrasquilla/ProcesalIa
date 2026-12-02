<?php

namespace App\Fuentes;

use Illuminate\Support\Facades\Cache;

/**
 * Pausa entre peticiones a una fuente compartida por todas las instancias del cliente y todos los
 * workers (Plan 2c, Task 11): la hora real de la última petición (también las que fallaron por
 * conexión o se reintentan) y la latencia media (media móvil 0,8 / 0,2) quedan en la caché, clave
 * "{fuente}-ritmo:peticion". Antes cada cliente pausaba solo entre sus propias peticiones, y hay un
 * cliente por caso: la primera petición de cada caso no esperaba.
 */
final class PausaCompartida
{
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

    /** Espera lo que falte de la pausa. */
    public static function esperar(string $fuente, int $pausaMs): void
    {
        $ms = self::esperaMs($fuente, $pausaMs);
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /** Anota una petición terminada ahora; con $latenciaMs (hubo respuesta), actualiza la media. */
    public static function registrar(string $fuente, ?int $latenciaMs): void
    {
        $p = Cache::get(self::clave($fuente));
        $previa = is_array($p) && isset($p['latencia']) ? (float) $p['latencia'] : null;
        $lat = $latenciaMs === null ? $previa : ($previa === null ? (float) $latenciaMs : 0.8 * $previa + 0.2 * $latenciaMs);
        Cache::put(self::clave($fuente), ['ultima' => microtime(true), 'latencia' => $lat], now()->addDays(7));
    }

    public static function latenciaMs(string $fuente): ?int
    {
        $p = Cache::get(self::clave($fuente));

        return is_array($p) && isset($p['latencia']) ? (int) round((float) $p['latencia']) : null;
    }
}
