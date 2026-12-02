<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Un solo canal a CPNU (Plan 2c, Task 4). Todo lote que le pide algo a CPNU (cola de recolección
 * o prioritaria) toma el lock compartido `cpnu-canal` mientras corre: hay dos workers (uno por
 * cola), pero nunca dos lotes hablando con CPNU a la vez, así que el ritmo (CPNU_PAUSA_MS) y el
 * enfriamiento (LimiteCpnu, que ya es global por la caché) valen para las dos colas.
 *
 * La prioritaria va primero: un lote de la cola de recolección no empieza, y entre caso y caso se
 * detiene y cede el canal, si hay un lote prioritario esperando (prioritariaEsperando()). El tiempo
 * que cada lote tiene el canal se suma por hora (registrarUso()): la confirmación continua descuenta
 * de su capacidad lo que usaron los demás lotes la hora anterior.
 */
final class CanalCpnu
{
    public const LOCK = 'cpnu-canal';

    /** Hora (timestamp) en que se tomó el canal; vence con el lock (ocupadoDesde()). */
    public const CLAVE_DESDE = 'cpnu-canal:desde';

    /**
     * Un prioritario cuenta como "esperando" si está disponible (available_at ya pasó) desde hace
     * menos de VIEJO_MIN, o reservado (en curso o esperando el canal) desde hace menos de VIEJO_MIN.
     * Uno más viejo indica que su worker no corre: la recolección no se detiene por él. Uno que aún
     * no está disponible no cuenta (el canal no queda ocioso esperándolo).
     */
    public const VIEJO_MIN = 10;

    /** Categorías del tiempo en el canal (registrarUso()). */
    public const CONFIRMACION = 'confirmacion';

    public const OTROS = 'otros';

    /**
     * Carga inicial (Task 10): aparte de OTROS, porque cede el canal a la confirmación; la
     * capacidad de la confirmación no la descuenta.
     */
    public const CARGA_INICIAL = 'carga_inicial';

    /**
     * Toma el canal por $segundos (más que el timeout del lote, por si el worker muere); con
     * $esperar > 0 espera hasta ese tiempo a que se libere. null si sigue ocupado.
     */
    public static function tomar(int $segundos, int $esperar = 0): ?Lock
    {
        $lock = Cache::lock(self::LOCK, $segundos);
        if ($esperar <= 0) {
            if (! $lock->get()) {
                return null;
            }
        } else {
            try {
                $lock->block($esperar);
            } catch (LockTimeoutException) {
                return null;
            }
        }
        Cache::put(self::CLAVE_DESDE, now()->getTimestamp(), $segundos);

        return $lock;
    }

    /** Suelta el canal tomado con tomar() (borra primero la marca: nadie la pisa mientras tanto). */
    public static function soltar(Lock $lock): void
    {
        Cache::forget(self::CLAVE_DESDE);
        $lock->release();
    }

    /** Desde cuándo un lote tiene el canal; null si está libre (o el lote murió y venció el lock). */
    public static function ocupadoDesde(): ?CarbonInterface
    {
        $ts = Cache::get(self::CLAVE_DESDE);

        return is_int($ts) ? Carbon::createFromTimestamp($ts) : null;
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
        $viejo = $ahora - self::VIEJO_MIN * 60;

        return DB::connection($cfg['connection'] ?? null)
            ->table($cfg['table'] ?? 'jobs')
            ->where('queue', RecolectarLote::COLA_PRIORITARIA)
            ->where(fn ($q) => $q->where(fn ($d) => $d->whereNull('reserved_at')->whereBetween('available_at', [$viejo, $ahora]))
                ->orWhere(fn ($r) => $r->whereNotNull('reserved_at')->where('reserved_at', '>=', $viejo)))
            ->exists();
    }

    /**
     * ¿Hay un lote prioritario o de la cola de recolección (confirmación, por radicado) esperando?
     * La carga inicial (prioridad menor) no toma el canal mientras tanto. Uno de recolección cuenta
     * si está disponible y sin reservar desde hace menos de VIEJO_MIN (uno más viejo indica que su
     * worker no corre).
     */
    public static function otrosEsperando(): bool
    {
        if (self::prioritariaEsperando()) {
            return true;
        }
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return false;
        }
        $ahora = now()->getTimestamp();

        return DB::connection($cfg['connection'] ?? null)
            ->table($cfg['table'] ?? 'jobs')
            ->where('queue', (string) config('fuentes.recoleccion.cola', 'recoleccion'))
            ->whereNull('reserved_at')
            ->whereBetween('available_at', [$ahora - self::VIEJO_MIN * 60, $ahora])
            ->exists();
    }

    /** Suma segundos de uso del canal en la hora en curso (UTC) para la categoría. */
    public static function registrarUso(string $categoria, int $segundos): void
    {
        if ($segundos <= 0) {
            return;
        }
        $clave = self::claveUso(now(), $categoria);
        Cache::add($clave, 0, now()->addHours(3));
        Cache::increment($clave, $segundos);
    }

    /** Segundos de uso del canal en la hora (UTC) de $momento para la categoría. */
    public static function usoEnHora(CarbonInterface $momento, string $categoria): int
    {
        return (int) Cache::get(self::claveUso($momento, $categoria), 0);
    }

    private static function claveUso(CarbonInterface $momento, string $categoria): string
    {
        return 'cpnu-canal:uso:'.$momento->copy()->utc()->format('Y-m-d-H').":{$categoria}";
    }
}
