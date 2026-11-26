<?php

namespace App\Recoleccion;

use App\Dominio\Calendario\CalendarioHabil;
use App\Jobs\RecolectarLote;
use App\Models\Revision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Confirmación continua (Plan 2c, Task 5). Reemplaza la recolección completa de cada hora: cada
 * hora (procesalia:confirmar-casos) se encola un lote con los casos confirmados hace más tiempo,
 * en CPNU y el portal, a ritmo seguro.
 *
 * - Día hábil: casos_activos / horas_habil (24) por hora, primero los que llevan más tiempo sin una
 *   consulta correcta de CPNU (el portal ya lo cubren las corridas de estados). Así cada caso se
 *   confirma al menos una vez al día.
 * - Fin de semana o festivo: verificación 1 a 1 de TODOS los casos, casos_activos / horas_no_habil
 *   (20) por hora (repartida en unas 20 horas, a cualquier hora), primero el más viejo en
 *   cualquiera de las dos fuentes.
 * - Tope: lo que cabe en una hora con un solo canal a CPNU (CanalCpnu), USO_HORA de la hora (el
 *   resto queda para la cola prioritaria y la corrida de estados): floor(3600 × USO_HORA / t_caso),
 *   con t_caso medido de la duracion_ms reciente (segundosPorCaso()). Si no alcanza, se encola la
 *   capacidad (al menos un caso) y queda un warning con el déficit: nunca se omite en silencio.
 * - Un caso encolado no se vuelve a encolar durante CLAVE_HORAS (si su lote aún no corrió).
 *
 * El resultado queda en la caché (CLAVE_RESULTADO) para /plataforma/recolector.
 */
final class ConfirmacionContinua
{
    public const CLAVE_RESULTADO = 'confirmacion-continua:resultado';

    public const PREFIJO_ENCOLADO = 'confirmacion-continua:encolado:';

    public const CLAVE_HORAS = 2;

    /** Fracción de cada hora que puede usar la confirmación en el canal de CPNU. */
    public const USO_HORA = 0.85;

    /** Revisiones correctas de CPNU en 24 h necesarias para usar la duración medida. */
    public const MIN_MUESTRAS = 20;

    public function __construct(
        private readonly PlanificadorRecoleccion $planificador,
        private readonly CalendarioHabil $calendario = new CalendarioHabil,
    ) {}

    /**
     * Casos por hora necesarios para cubrirlos a todos en el día y los que caben en una hora.
     *
     * @return array{necesarios: int, capacidad: int}
     */
    public static function tamano(int $casos, bool $habil, float $segundosPorCaso): array
    {
        return [
            'necesarios' => (int) ceil($casos / self::horas($habil)),
            'capacidad' => (int) floor(3600 * self::USO_HORA / max(0.1, $segundosPorCaso)),
        ];
    }

    public static function horas(bool $habil): int
    {
        return max(1, (int) config($habil ? 'fuentes.confirmacion.horas_habil' : 'fuentes.confirmacion.horas_no_habil', $habil ? 24 : 20));
    }

    /**
     * Segundos por caso (CPNU + portal): promedio de duracion_ms de las revisiones correctas de las
     * últimas 24 h; con menos de MIN_MUESTRAS de CPNU, fuentes.confirmacion.segundos_por_caso.
     */
    public static function segundosPorCaso(): float
    {
        $filas = Revision::query()->toBase()
            ->where('inicio', '>=', now()->subDay())
            ->whereIn('resultado', ['ok', 'sin_cambios'])
            ->whereNotNull('duracion_ms')
            ->groupBy('fuente')
            ->selectRaw('fuente, count(*) as n, avg(duracion_ms) as ms')
            ->get()->keyBy('fuente');
        if ((int) ($filas->get('cpnu')->n ?? 0) < self::MIN_MUESTRAS) {
            return max(0.1, (float) config('fuentes.confirmacion.segundos_por_caso', 20));
        }

        return ((float) $filas->get('cpnu')->ms + (float) ($filas->get('portal')->ms ?? 0)) / 1000;
    }

    /**
     * Encola el lote de esta hora.
     *
     * @return array<string, mixed>
     */
    public function despachar(): array
    {
        $habil = $this->calendario->esHabil(now());
        $ids = $this->planificador->casosConSeguimientoActivo();
        $segundos = self::segundosPorCaso();
        ['necesarios' => $necesarios, 'capacidad' => $capacidad] = self::tamano(count($ids), $habil, $segundos);
        $deficit = max(0, $necesarios - $capacidad);
        $cupo = $necesarios === 0 ? 0 : min($necesarios, max(1, $capacidad));

        $elegidos = array_slice(array_values(array_filter(
            $this->ordenar($ids, $habil ? ['cpnu'] : ReconciliadorCaso::FUENTES),
            fn (int $id) => ! Cache::has(self::PREFIJO_ENCOLADO.$id),
        )), 0, $cupo);
        foreach (array_chunk($elegidos, max(1, (int) config('fuentes.recoleccion.lote', 10))) as $lote) {
            dispatch(new RecolectarLote($lote, ReconciliadorCaso::FUENTES));
            foreach ($lote as $id) {
                Cache::put(self::PREFIJO_ENCOLADO.$id, 1, now()->addHours(self::CLAVE_HORAS));
            }
        }

        $res = [
            'despachado_at' => now()->toIso8601String(),
            'habil' => $habil,
            'horas' => self::horas($habil),
            'casos' => count($ids),
            'necesarios' => $necesarios,
            'capacidad' => $capacidad,
            'segundos_por_caso' => round($segundos, 1),
            'encolados' => count($elegidos),
            'deficit' => $deficit,
        ];
        Cache::forever(self::CLAVE_RESULTADO, $res);

        if ($deficit > 0) {
            // Solo conteos. El dueño debe aumentar la capacidad (docs/runbook.md §8.3).
            Log::warning('Confirmación continua: los casos no caben en la capacidad por hora; no todos se confirmarán hoy. Aumente la capacidad.', [
                'casos' => count($ids),
                'habil' => $habil,
                'necesarios_por_hora' => $necesarios,
                'capacidad_por_hora' => $capacidad,
                'deficit_por_hora' => $deficit,
                'segundos_por_caso' => $res['segundos_por_caso'],
            ]);
        }

        return $res;
    }

    /**
     * Primero los que llevan más tiempo sin una consulta correcta (ok o sin_cambios) en alguna de
     * $fuentes (una nunca consultada cuenta como la más antigua); empate: por id.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $fuentes
     * @return list<int>
     */
    public function ordenar(array $ids, array $fuentes): array
    {
        $ultimas = [];
        foreach (array_chunk($ids, 500) as $parte) {
            Revision::query()->toBase()
                ->whereIn('caso_id', $parte)
                ->whereIn('fuente', $fuentes)
                ->whereIn('resultado', ['ok', 'sin_cambios'])
                ->groupBy('caso_id', 'fuente')
                ->selectRaw('caso_id, fuente, max(inicio) as ultima')
                ->get()
                ->each(function ($f) use (&$ultimas) {
                    $ultimas[(int) $f->caso_id][$f->fuente] = Carbon::parse($f->ultima)->getTimestamp();
                });
        }
        $clave = fn (int $id) => min(array_map(fn (string $f) => $ultimas[$id][$f] ?? 0, $fuentes));
        usort($ids, fn (int $a, int $b) => [$clave($a), $a] <=> [$clave($b), $b]);

        return $ids;
    }
}
