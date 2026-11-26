<?php

namespace App\Recoleccion;

use Illuminate\Support\Facades\Cache;

/**
 * Resultado del día de cada juzgado en las corridas de estados (Plan 2c, Task 5), para la
 * verificación de las 09:00 (BarridoMatutino). Lo registra DescargarEstadoDespacho en la caché,
 * por día de la corrida y juzgado (despachos_portal.id): solo un código, nunca nombres.
 *
 * LEIDO se conserva el resto del día (las corridas siguientes solo buscan estados nuevos); los
 * demás los reemplaza la corrida siguiente.
 */
final class EstadosDelDia
{
    /** Se leyó un estado (del día o de un hábil anterior subido tarde): cubre a sus casos. */
    public const LEIDO = 'leido';

    /** La búsqueda respondió sin estado nuevo y el prefijo está al día: cubre a sus casos. */
    public const SIN_ESTADO = 'sin_estado';

    /** Sin estado y el prefijo lleva más de 3 hábiles sin resultados: sus casos van por radicado. */
    public const PREFIJO_VIEJO = 'prefijo_sin_resultados';

    /** El estado no tiene el formato de Justicia XXI: sus casos van por radicado. */
    public const SIN_FORMATO = 'sin_formato';

    /** Falló la búsqueda, la descarga o el trabajo: sus casos van por radicado. */
    public const FALLIDO = 'fallido';

    /** Estados que cubren a los casos del juzgado sin revisarlos uno a uno. */
    public const CUBREN = [self::LEIDO, self::SIN_ESTADO];

    private const TTL_HORAS = 72;

    public static function registrar(string $dia, int $despachoPortalId, string $resultado): void
    {
        $clave = self::clave($dia, $despachoPortalId);
        if ($resultado !== self::LEIDO && Cache::get($clave) === self::LEIDO) {
            return;
        }
        Cache::put($clave, $resultado, now()->addHours(self::TTL_HORAS));
    }

    public static function de(string $dia, int $despachoPortalId): ?string
    {
        $r = Cache::get(self::clave($dia, $despachoPortalId));

        return is_string($r) ? $r : null;
    }

    private static function clave(string $dia, int $despachoPortalId): string
    {
        return "estados-del-dia:{$dia}:{$despachoPortalId}";
    }
}
