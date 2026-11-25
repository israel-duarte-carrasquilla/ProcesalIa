<?php

namespace App\Recoleccion;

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
        $hasta = now()->addMinutes(max(1, (int) config('fuentes.cpnu.enfriamiento_min', 15)));
        Cache::put(self::CLAVE, $hasta, $hasta);
    }

    public static function activo(): bool
    {
        $hasta = Cache::get(self::CLAVE);

        return $hasta !== null && Carbon::parse($hasta)->isFuture();
    }
}
