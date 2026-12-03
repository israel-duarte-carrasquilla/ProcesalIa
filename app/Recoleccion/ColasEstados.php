<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use App\Models\Revision;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Envíos de la corrida de estados (Plan 2c, Task 3) a las colas de recolección, sin duplicados:
 * - prioritaria(): casos que aparecieron en un estado leído. Una vez por estado (publicación) y
 *   caso (clave de caché), con ambas fuentes, en la cola 'prioritaria'.
 * - porRadicado(): casos que la corrida no cubre por juzgado (sin prefijo, sin formato, sin
 *   despacho, estado que falló). CPNU (ligera) en lotes de la cola de recolección con propósito
 *   POR_RADICADO, a lo sumo una vez al día por caso (no si ya tuvo CPNU correcta hoy o en las
 *   últimas 20 h), y el portal aparte, en cada corrida, en lotes de la cola 'portal' (portal(), Task 11). Contrapresión: la clave del caso (RecolectarLote::clavePendiente) dura hasta
 *   que el lote lo hace (RecolectarLote::hecho(), también en failed()), así una corrida no lo
 *   vuelve a encolar mientras su lote siga pendiente o en curso; tope de seguridad 7 h.
 */
final class ColasEstados
{
    /** Casos por lote prioritario: 3 × (CPNU + portal) caben con holgura en los 300 s del lote. */
    public const LOTE_PRIORITARIA = 3;

    /** Una consulta correcta de CPNU en estas horas (o desde las 00:00 de hoy) es la del día (desdeCpnuDelDia()). */
    public const HORAS_CPNU_DEL_DIA = 20;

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
        // CPNU (revisión ligera) en la cola de recolección, con el canal de CPNU, a lo sumo una vez
        // al día por caso: no va si ya tuvo una consulta correcta de CPNU hoy o en las últimas 20 h
        // (la prioritaria, por un estado, sí la repite).
        $yaRevisados = array_flip(self::conCpnuDelDia($casoIds, self::desdeCpnuDelDia()));
        $sinCpnu = array_values(array_filter(array_map('intval', $casoIds), fn (int $id) => ! isset($yaRevisados[$id])));
        $cpnu = self::enviar($sinCpnu, RecolectarLote::clavePendiente(RecolectarLote::POR_RADICADO, 0, true), $hasta,
            fn (array $ids) => dispatch((new RecolectarLote($ids, ['cpnu']))->para(RecolectarLote::POR_RADICADO)), $tamano);
        // El portal aparte (Task 11): cola 'portal', sin el canal de CPNU.
        $portal = self::portal($casoIds);
        $todos = array_values(array_unique([...$cpnu, ...$portal]));
        sort($todos);

        return $todos;
    }

    /**
     * ¿Hay trabajos de la cola de estados esperando (disponibles, sin reservar, de hace menos de
     * CanalCpnu::VIEJO_MIN)? La corrida de estados tiene prioridad sobre el portal: mientras tanto,
     * los lotes de la cola portal y la carga inicial le ceden el portal. Solo con la cola database.
     */
    public static function estadosEsperando(): bool
    {
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return false;
        }
        $ahora = now()->getTimestamp();

        return DB::connection($cfg['connection'] ?? null)->table($cfg['table'] ?? 'jobs')
            ->where('queue', (string) config('fuentes.estados.cola', 'estados'))
            ->whereNull('reserved_at')
            ->whereBetween('available_at', [$ahora - CanalCpnu::VIEJO_MIN * 60, $ahora])
            ->exists();
    }

    /**
     * Desde cuándo una consulta correcta de CPNU cuenta como "la del día" para $momento: la más
     * temprana entre las 00:00 de Bogotá de ese día y 20 h antes.
     */
    public static function desdeCpnuDelDia(?CarbonInterface $momento = null): Carbon
    {
        $m = Carbon::instance($momento ?? now());
        $inicioDia = $m->copy()->setTimezone((string) config('app.display_timezone', 'America/Bogota'))->startOfDay()->utc();
        $hace20 = $m->copy()->utc()->subHours(self::HORAS_CPNU_DEL_DIA);

        return $inicioDia->lt($hace20) ? $inicioDia : $hace20;
    }

    /**
     * De $casoIds, los que tienen una consulta correcta (ok o sin_cambios) de CPNU desde $desde.
     *
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    public static function conCpnuDelDia(array $casoIds, CarbonInterface $desde): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $casoIds))), 500) as $parte) {
            array_push($out, ...Revision::query()->toBase()->whereIn('caso_id', $parte)->where('fuente', 'cpnu')
                ->whereIn('resultado', ['ok', 'sin_cambios'])->where('inicio', '>=', $desde)
                ->distinct()->pluck('caso_id')->map(fn ($id) => (int) $id)->all());
        }

        return $out;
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
        $hasta = now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1);
        $tamano = max(1, (int) config('fuentes.recoleccion.lote', 10));
        $ventana = [];
        if (BarridoMatutino::enVentana()) {
            // Garantía de la mañana: los que aún no tienen portal desde las 08:00 van a la cola que el
            // worker atiende primero, aunque sigan en un lote viejo (de las 07:00) de la cola portal.
            $cubiertos = array_flip(self::conPortalDesde($casoIds, BarridoMatutino::inicioDeHoy()));
            $faltan = array_values(array_filter(array_map('intval', $casoIds), fn (int $id) => ! isset($cubiertos[$id])));
            $ventana = self::enviar($faltan, RecolectarLote::clavePendiente(RecolectarLote::PORTAL_VENTANA, 0, true), $hasta,
                fn (array $ids) => dispatch(RecolectarLote::portal($ids, ventana: true)), $tamano);
            $casoIds = array_keys($cubiertos);
        }
        $normal = self::enviar($casoIds, RecolectarLote::clavePendiente(RecolectarLote::PORTAL, 0, true), $hasta,
            fn (array $ids) => dispatch(RecolectarLote::portal($ids)), $tamano);
        $todos = [...$ventana, ...$normal];
        sort($todos);

        return $todos;
    }

    /**
     * De $casoIds, los que tienen una revisión correcta (ok o sin_cambios) del portal desde $desde.
     *
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    private static function conPortalDesde(array $casoIds, CarbonInterface $desde): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $casoIds))), 500) as $parte) {
            array_push($out, ...Revision::query()->toBase()->whereIn('caso_id', $parte)->where('fuente', 'portal')
                ->whereIn('resultado', ['ok', 'sin_cambios'])->where('inicio', '>=', $desde)
                ->distinct()->pluck('caso_id')->map(fn ($id) => (int) $id)->all());
        }

        return $out;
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
