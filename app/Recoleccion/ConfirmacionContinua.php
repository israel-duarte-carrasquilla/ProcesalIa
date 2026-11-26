<?php

namespace App\Recoleccion;

use App\Dominio\Calendario\CalendarioHabil;
use App\Jobs\RecolectarLote;
use App\Models\Revision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Confirmación continua (Plan 2c, Task 5). Reemplaza la recolección completa de cada hora: cada
 * hora (procesalia:confirmar-casos) se encola un lote con los casos confirmados hace más tiempo,
 * en CPNU y el portal, a ritmo seguro.
 *
 * - Día hábil: casos_activos / (horas_habil (24) × CONFIRMACION_CADA_DIAS (1)) por hora, primero los que llevan más tiempo sin una
 *   consulta correcta de CPNU (el portal ya lo cubren las corridas de estados). Así cada caso se
 *   confirma al menos una vez al día.
 * - Fin de semana o festivo: verificación 1 a 1 de TODOS los casos, casos_activos / horas_no_habil
 *   (20) por hora (repartida en unas 20 horas, a cualquier hora), primero el más viejo en
 *   cualquiera de las dos fuentes.
 * - Tope: lo que cabe en una hora con un solo canal a CPNU (CanalCpnu):
 *   floor(max(0, 3600 × USO_HORA − canal usado la hora anterior por los demás lotes) / t_caso),
 *   con t_caso medido de la duracion_ms reciente (segundosPorCaso()), menos los casos de
 *   confirmación aún en cola (atraso). Si no alcanza, se encola la capacidad (al menos un caso) y
 *   queda un warning con el déficit (y otro con el atraso): nunca se omite en silencio.
 * - Un caso encolado no se vuelve a encolar hasta que su lote lo hace (RecolectarLote::hecho).
 *
 * El resultado queda en la caché (CLAVE_RESULTADO) para /plataforma/recolector.
 */
final class ConfirmacionContinua
{
    public const CLAVE_RESULTADO = 'confirmacion-continua:resultado';

    public const PREFIJO_DEFICIT = 'confirmacion-continua:deficit-maximo:';

    /** Fracción útil de cada hora del canal (margen por reinicios de workers); de ella se descuenta lo que usaron los demás lotes. */
    public const USO_HORA = 0.9;

    /** Revisiones correctas de CPNU en 24 h necesarias para usar la duración medida. */
    public const MIN_MUESTRAS = 20;

    public function __construct(
        private readonly PlanificadorRecoleccion $planificador,
        private readonly CalendarioHabil $calendario = new CalendarioHabil,
    ) {}

    /**
     * Casos por hora necesarios para cubrirlos a todos en el plazo y los que caben en una hora:
     * floor(max(0, 3600 × USO_HORA − $usadoOtros) / t_caso), donde $usadoOtros son los segundos de
     * canal que usaron la hora anterior la prioritaria, lo por radicado y los seguimientos.
     *
     * @return array{necesarios: int, capacidad: int}
     */
    public static function tamano(int $casos, bool $habil, float $segundosPorCaso, int $usadoOtros = 0): array
    {
        return [
            'necesarios' => (int) ceil($casos / self::horas($habil)),
            'capacidad' => (int) floor(max(0, 3600 * self::USO_HORA - $usadoOtros) / max(0.1, $segundosPorCaso)),
        ];
    }

    /**
     * Horas en que se reparte la confirmación de todos los casos. Hábil: horas_habil × cada_dias
     * (CONFIRMACION_CADA_DIAS: días entre confirmaciones de CPNU de cada caso). Fin de semana o
     * festivo: horas_no_habil (la verificación 1 a 1 de todos los casos; cada_dias no aplica).
     */
    public static function horas(bool $habil): int
    {
        if (! $habil) {
            return max(1, (int) config('fuentes.confirmacion.horas_no_habil', 20));
        }

        return max(1, (int) config('fuentes.confirmacion.horas_habil', 24)) * max(1, (int) config('fuentes.confirmacion.cada_dias', 1));
    }

    /** Mayor déficit por hora registrado en el día (Bogotá, Y-m-d); para el resumen diario. */
    public static function deficitMaximoDelDia(string $dia): int
    {
        return (int) Cache::get(self::PREFIJO_DEFICIT.$dia, 0);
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
        $usadoOtros = CanalCpnu::usoEnHora(now()->subHour(), CanalCpnu::OTROS);
        ['necesarios' => $necesarios, 'capacidad' => $capacidad] = self::tamano(count($ids), $habil, $segundos, $usadoOtros);
        $deficit = max(0, $necesarios - $capacidad);
        // Contrapresión: los casos de confirmación aún en cola (de horas anteriores) restan del tope.
        $atraso = $this->casosEnCola();
        $cupo = $necesarios === 0 ? 0 : max(0, min($necesarios, max(1, $capacidad) - $atraso));

        $clave = fn (int $id) => RecolectarLote::clavePendiente(RecolectarLote::CONFIRMACION, $id);
        $elegidos = array_slice(array_values(array_filter(
            $this->ordenar($ids, $habil ? ['cpnu'] : ReconciliadorCaso::FUENTES),
            fn (int $id) => ! Cache::has($clave($id)),
        )), 0, $cupo);
        foreach (array_chunk($elegidos, max(1, (int) config('fuentes.recoleccion.lote', 10))) as $lote) {
            $pendiente = dispatch((new RecolectarLote($lote, ReconciliadorCaso::FUENTES))->para(RecolectarLote::CONFIRMACION));
            unset($pendiente); // encola aquí, antes de poner las claves
            foreach ($lote as $id) {
                // Hasta que el lote haga el caso (RecolectarLote::hecho); tope de seguridad.
                Cache::put($clave($id), 1, now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1));
            }
        }

        $dia = now()->setTimezone('America/Bogota')->format('Y-m-d');
        $res = [
            'despachado_at' => now()->toIso8601String(),
            'habil' => $habil,
            'horas' => self::horas($habil),
            'casos' => count($ids),
            'necesarios' => $necesarios,
            'capacidad' => $capacidad,
            'segundos_por_caso' => round($segundos, 1),
            'usado_otros_s' => $usadoOtros,
            'atraso' => $atraso,
            'encolados' => count($elegidos),
            'deficit' => $deficit,
        ];
        Cache::forever(self::CLAVE_RESULTADO, $res);
        Cache::put(self::PREFIJO_DEFICIT.$dia, max($deficit, self::deficitMaximoDelDia($dia)), now()->addDays(7));

        if ($deficit > 0) {
            // Solo conteos. El dueño debe aumentar la capacidad (docs/runbook.md §8.3).
            Log::warning('Confirmación continua: los casos no caben en la capacidad por hora; no todos se confirmarán en el plazo. Aumente la capacidad o CONFIRMACION_CADA_DIAS.', [
                'casos' => count($ids),
                'habil' => $habil,
                'necesarios_por_hora' => $necesarios,
                'capacidad_por_hora' => $capacidad,
                'deficit_por_hora' => $deficit,
                'segundos_por_caso' => $res['segundos_por_caso'],
                'usado_otros_s' => $usadoOtros,
            ]);
        }
        if ($atraso > 0 && $cupo < min($necesarios, max(1, $capacidad))) {
            Log::warning('Confirmación continua con atraso: quedan lotes de horas anteriores en la cola; se encolan menos.', [
                'casos_en_cola' => $atraso,
                'encolados' => count($elegidos),
            ]);
        }

        return $res;
    }

    /** Casos en lotes de confirmación pendientes o en curso (lotes × tamaño de lote). Solo con la cola database. */
    private function casosEnCola(): int
    {
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return 0;
        }
        $lotes = DB::connection($cfg['connection'] ?? null)->table($cfg['table'] ?? 'jobs')
            ->where('queue', (string) config('fuentes.recoleccion.cola', 'recoleccion'))
            ->where('payload', 'like', '%"displayName":"RecolectarLote:'.RecolectarLote::CONFIRMACION.'"%')
            ->count();

        return $lotes * max(1, (int) config('fuentes.recoleccion.lote', 10));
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
