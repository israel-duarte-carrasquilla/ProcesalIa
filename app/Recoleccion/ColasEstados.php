<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use Illuminate\Support\Facades\Cache;

/**
 * Envíos de la corrida de estados (Plan 2c, Task 3) a las colas de recolección, sin duplicados:
 * - prioritaria(): casos que aparecieron en un estado leído. Una vez por caso y por día (clave
 *   de caché), con ambas fuentes, en la cola 'prioritaria'.
 * - porRadicado(): casos que la corrida no cubre por juzgado (sin prefijo, sin formato, sin
 *   despacho, estado que falló). Lotes normales del planificador (cola de recolección) con ambas
 *   fuentes; la clave dura POR_RADICADO_MIN para que la corrida y sus trabajos no los repitan,
 *   pero la corrida de la hora siguiente sí los vuelva a mandar.
 */
final class ColasEstados
{
    public const POR_RADICADO_MIN = 50;

    /**
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function prioritaria(array $casoIds, string $dia): array
    {
        $nuevos = self::nuevos($casoIds, "estados:prioritaria:{$dia}:", now()->addHours(26));
        foreach (array_chunk($nuevos, self::tamanoLote()) as $ids) {
            dispatch(RecolectarLote::prioritaria($ids));
        }

        return $nuevos;
    }

    /**
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function porRadicado(array $casoIds, string $dia): array
    {
        $nuevos = self::nuevos($casoIds, "estados:por-radicado:{$dia}:", now()->addMinutes(self::POR_RADICADO_MIN));
        foreach (array_chunk($nuevos, self::tamanoLote()) as $ids) {
            RecolectarLote::dispatch($ids, ReconciliadorCaso::FUENTES);
        }

        return $nuevos;
    }

    /**
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    private static function nuevos(array $casoIds, string $prefijo, \DateTimeInterface $hasta): array
    {
        $ids = array_values(array_unique(array_map('intval', $casoIds)));
        sort($ids);

        return array_values(array_filter($ids, fn (int $id) => Cache::add($prefijo.$id, 1, $hasta)));
    }

    private static function tamanoLote(): int
    {
        return max(1, (int) config('fuentes.recoleccion.lote', 10));
    }
}
