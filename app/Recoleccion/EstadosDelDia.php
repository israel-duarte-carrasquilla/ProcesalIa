<?php

namespace App\Recoleccion;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Resultado del día de cada juzgado en las corridas de estados (Plan 2c, Task 5), para la
 * verificación de las 09:00 (BarridoMatutino). Lo registra DescargarEstadoDespacho en la caché,
 * por día de la corrida y juzgado (despachos_portal.id): solo un código, nunca nombres.
 *
 * Cada registro guarda la hora: la verificación de las 09:50 solo cuenta lo registrado en su
 * ventana (08:00-09:50). La hora del último LEIDO se conserva aunque una corrida posterior falle.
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

    /**
     * Registra el resultado de una corrida, con la hora. Guarda además la hora del último LEIDO:
     * una corrida posterior que falla no borra que el estado ya se leyó.
     */
    public static function registrar(string $dia, int $despachoPortalId, string $resultado): void
    {
        $clave = self::clave($dia, $despachoPortalId);
        $antes = self::fila($clave);
        $ahora = now()->getTimestamp();
        Cache::put($clave, [
            'r' => $resultado,
            'at' => $ahora,
            'leido_at' => $resultado === self::LEIDO ? $ahora : ($antes['leido_at'] ?? null),
        ], now()->addHours(self::TTL_HORAS));
    }

    /** Último resultado del día (cualquier hora). */
    public static function de(string $dia, int $despachoPortalId): ?string
    {
        return self::fila(self::clave($dia, $despachoPortalId))['r'] ?? null;
    }

    /**
     * Resultado del día dentro de la ventana [$desde, $hasta]: LEIDO si se leyó un estado en la
     * ventana (aunque una corrida posterior fallara); si no, el último resultado si cae en la
     * ventana; null si ninguna corrida del día registró nada en ella.
     */
    public static function enVentana(string $dia, int $despachoPortalId, CarbonInterface $desde, CarbonInterface $hasta): ?string
    {
        $f = self::fila(self::clave($dia, $despachoPortalId));
        $en = fn ($ts) => is_int($ts) && $ts >= $desde->getTimestamp() && $ts <= $hasta->getTimestamp();
        if ($en($f['leido_at'] ?? null)) {
            return self::LEIDO;
        }

        return $en($f['at'] ?? null) ? ($f['r'] ?? null) : null;
    }

    /** @return array{r?: string, at?: int, leido_at?: ?int} */
    private static function fila(string $clave): array
    {
        $f = Cache::get($clave);

        return is_array($f) ? $f : [];
    }

    private static function clave(string $dia, int $despachoPortalId): string
    {
        return "estados-del-dia:{$dia}:{$despachoPortalId}";
    }
}
