<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\RitmoCpnu;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Enfriamiento tras un límite de CPNU (HTTP 403/429, ErrorFuente 'limitado'). Mientras
 * `cpnu-limitado-hasta` esté en el futuro, la recolección no hace peticiones a CPNU; el portal
 * sigue. No afecta a las sondas del monitor de disponibilidad.
 */
final class LimiteCpnu
{
    public const CLAVE = 'cpnu-limitado-hasta';

    public const MENSAJE_OMITIDO = 'omitido por límite de CPNU';

    public static function activar(): void
    {
        // Ritmo adaptativo (Task 11): sube la pausa una vez por límite (no otra vez si el mismo
        // enfriamiento ya está en curso).
        if (! self::activo()) {
            RitmoCpnu::limitado();
        }
        $hasta = now()->addMinutes(max(1, (int) config('fuentes.cpnu.enfriamiento_min', 15)));
        Cache::put(self::CLAVE, $hasta, $hasta);
    }

    public static function activo(): bool
    {
        return self::hasta() !== null;
    }

    /** Fin del enfriamiento en curso; null si no hay. */
    public static function hasta(): ?Carbon
    {
        $hasta = Cache::get(self::CLAVE);
        if ($hasta === null) {
            return null;
        }
        $hasta = Carbon::parse($hasta);

        return $hasta->isFuture() ? $hasta : null;
    }
}
