<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use Illuminate\Support\Facades\Cache;

/**
 * Envíos de la corrida de estados (Plan 2c, Task 3) a las colas de recolección, sin duplicados:
 * - prioritaria(): casos que aparecieron en un estado leído. Una vez por estado (publicación) y
 *   caso (clave de caché), con ambas fuentes, en la cola 'prioritaria'.
 * - porRadicado(): casos que la corrida no cubre por juzgado (sin prefijo, sin formato, sin
 *   despacho, estado que falló). CPNU (ligera) en lotes de la cola de recolección con propósito
 *   POR_RADICADO, y el portal aparte en lotes de la cola 'portal' (portal(), Task 11). Contrapresión: la clave del caso (RecolectarLote::clavePendiente) dura hasta
 *   que el lote lo hace (RecolectarLote::hecho(), también en failed()), así una corrida no lo
 *   vuelve a encolar mientras su lote siga pendiente o en curso; tope de seguridad 7 h.
 */
final class ColasEstados
{
    /** Casos por lote prioritario: 3 × (CPNU + portal) caben con holgura en los 300 s del lote. */
    public const LOTE_PRIORITARIA = 3;

    /**
     * Casos que aparecieron en un estado: una vez por estado (publicación) y caso.
     *
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function prioritaria(array $casoIds, int $publicacionId): array
    {
        return self::enviar($casoIds, "estados:prioritaria:{$publicacionId}:", now()->addDays(3),
            fn (array $ids) => dispatch(RecolectarLote::prioritaria($ids)), self::LOTE_PRIORITARIA);
    }

    /**
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function porRadicado(array $casoIds): array
    {
        $hasta = now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1);
        $tamano = max(1, (int) config('fuentes.recoleccion.lote', 10));
        // CPNU (revisión ligera) en la cola de recolección, con el canal de CPNU.
        $cpnu = self::enviar($casoIds, RecolectarLote::clavePendiente(RecolectarLote::POR_RADICADO, 0, true), $hasta,
            fn (array $ids) => dispatch((new RecolectarLote($ids, ['cpnu']))->para(RecolectarLote::POR_RADICADO)), $tamano);
        // El portal aparte (Task 11): cola 'portal', sin el canal de CPNU.
        $portal = self::portal($casoIds);
        $todos = array_values(array_unique([...$cpnu, ...$portal]));
        sort($todos);

        return $todos;
    }

    /**
     * Casos al portal por radicado en lotes de la cola 'portal' (RecolectarLote::portal()), sin
     * duplicados mientras su lote siga pendiente o en curso (clave lote-pendiente:portal:{caso}).
     *
     * @param  list<int>  $casoIds
     * @return list<int> los encolados ahora
     */
    public static function portal(array $casoIds): array
    {
        return self::enviar($casoIds, RecolectarLote::clavePendiente(RecolectarLote::PORTAL, 0, true), now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1),
            fn (array $ids) => dispatch(RecolectarLote::portal($ids)), max(1, (int) config('fuentes.recoleccion.lote', 10)));
    }

    /**
     * Encola en lotes los casos sin clave y pone la clave solo DESPUÉS de encolar su lote: si el
     * envío falla, el siguiente intento los vuelve a mandar.
     *
     * @param  list<int>  $casoIds
     * @param  callable(list<int>): mixed  $encolar
     * @return list<int>
     */
    private static function enviar(array $casoIds, string $prefijo, \DateTimeInterface $hasta, callable $encolar, int $tamano): array
    {
        $ids = array_values(array_unique(array_map('intval', $casoIds)));
        sort($ids);
        $nuevos = array_values(array_filter($ids, fn (int $id) => ! Cache::has($prefijo.$id)));

        $enviados = [];
        foreach (array_chunk($nuevos, $tamano) as $lote) {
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
