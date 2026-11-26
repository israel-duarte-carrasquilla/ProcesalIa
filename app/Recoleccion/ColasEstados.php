<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use Illuminate\Support\Facades\Cache;

/**
 * Envíos de la corrida de estados (Plan 2c, Task 3) a las colas de recolección, sin duplicados:
 * - prioritaria(): casos que aparecieron en un estado leído. Una vez por estado (publicación) y
 *   caso (clave de caché), con ambas fuentes, en la cola 'prioritaria'.
 * - porRadicado(): casos que la corrida no cubre por juzgado (sin prefijo, sin formato, sin
 *   despacho, estado que falló). Lotes normales del planificador (cola de recolección) con ambas
 *   fuentes; la clave dura POR_RADICADO_MIN para que la corrida y sus trabajos no los repitan,
 *   pero la corrida de la hora siguiente sí los vuelva a mandar.
 */
final class ColasEstados
{
    public const POR_RADICADO_MIN = 50;

    /**
     * Casos que aparecieron en un estado: una vez por estado (publicación) y caso.
     *
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function prioritaria(array $casoIds, int $publicacionId): array
    {
        return self::enviar($casoIds, "estados:prioritaria:{$publicacionId}:", now()->addDays(3),
            fn (array $ids) => dispatch(RecolectarLote::prioritaria($ids)));
    }

    /**
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function porRadicado(array $casoIds, string $dia): array
    {
        return self::enviar($casoIds, "estados:por-radicado:{$dia}:", now()->addMinutes(self::POR_RADICADO_MIN),
            fn (array $ids) => RecolectarLote::dispatch($ids, ReconciliadorCaso::FUENTES));
    }

    /**
     * Encola en lotes los casos sin clave y pone la clave solo DESPUÉS de encolar su lote: si el
     * envío falla, el siguiente intento los vuelve a mandar.
     *
     * @param  list<int>  $casoIds
     * @param  callable(list<int>): mixed  $encolar
     * @return list<int>
     */
    private static function enviar(array $casoIds, string $prefijo, \DateTimeInterface $hasta, callable $encolar): array
    {
        $ids = array_values(array_unique(array_map('intval', $casoIds)));
        sort($ids);
        $nuevos = array_values(array_filter($ids, fn (int $id) => ! Cache::has($prefijo.$id)));

        $enviados = [];
        foreach (array_chunk($nuevos, max(1, (int) config('fuentes.recoleccion.lote', 10))) as $lote) {
            $pendiente = $encolar($lote);
            unset($pendiente); // PendingDispatch encola al destruirse: aquí, antes de poner la clave
            foreach ($lote as $id) {
                Cache::put($prefijo.$id, 1, $hasta);
            }
            array_push($enviados, ...$lote);
        }

        return $enviados;
    }
}
