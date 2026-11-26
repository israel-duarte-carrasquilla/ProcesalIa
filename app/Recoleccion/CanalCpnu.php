<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Un solo canal a CPNU (Plan 2c, Task 4). Todo lote que le pide algo a CPNU (cola de recolección
 * o prioritaria) toma el lock compartido `cpnu-canal` mientras corre: hay dos workers (uno por
 * cola), pero nunca dos lotes hablando con CPNU a la vez, así que el ritmo (CPNU_PAUSA_MS) y el
 * enfriamiento (LimiteCpnu, que ya es global por la caché) valen para las dos colas.
 *
 * La prioritaria va primero: un lote de la cola de recolección no empieza, y entre caso y caso se
 * detiene y cede el canal, si hay un lote prioritario esperando (prioritariaEsperando()).
 */
final class CanalCpnu
{
    public const LOCK = 'cpnu-canal';

    /**
     * Un prioritario cuenta como "esperando" si está disponible (o lo estará en unos segundos: el
     * que encontró el canal ocupado vuelve en RecolectarLote::ESPERA_PRIORITARIA) y no lleva más de
     * VIEJO_MIN disponible sin que nadie lo tome. Uno más viejo indica que su worker no corre: la
     * recolección no se detiene por él (y en cuanto el worker vuelve, se reordena solo: el
     * prioritario que encuentra el canal ocupado vuelve con available_at nuevo).
     */
    public const PRONTO_SEGUNDOS = 15;

    public const VIEJO_MIN = 10;

    /** Toma el canal por $segundos (más que el timeout del lote, por si el worker muere); null si está ocupado. */
    public static function tomar(int $segundos): ?Lock
    {
        $lock = Cache::lock(self::LOCK, $segundos);

        return $lock->get() ? $lock : null;
    }

    /** ¿Hay un lote prioritario esperando? Una consulta barata a `jobs` (solo con la cola database). */
    public static function prioritariaEsperando(): bool
    {
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return false;
        }
        $ahora = now()->getTimestamp();

        return DB::connection($cfg['connection'] ?? null)
            ->table($cfg['table'] ?? 'jobs')
            ->where('queue', RecolectarLote::COLA_PRIORITARIA)
            ->whereNull('reserved_at')
            ->whereBetween('available_at', [$ahora - self::VIEJO_MIN * 60, $ahora + self::PRONTO_SEGUNDOS])
            ->exists();
    }
}
