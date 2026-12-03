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
 * Confirmación continua (Plan 2c, Task 5; revisión ligera desde la Task 11). Cada hora
 * (procesalia:confirmar-casos) se encola un lote de CPNU (revisión ligera: una petición por radicado
 * si nada cambió) con los casos revisados hace más tiempo. Meta: el 100 % de los casos activos cada
 * día (el dueño rechazó revisar cada 2 días; ya no existe CONFIRMACION_CADA_DIAS).
 *
 * - Día hábil: casos_activos / horas_habil (24) por hora, primero los que tienen el refresco semanal
 *   vencido (RefrescoSemanal::casosVencidos()) y luego los que llevan más tiempo sin una consulta
 *   correcta de CPNU. El portal no va aquí: lo cubren las corridas de estados y, para los
 *   casos sin cobertura de estados, los lotes por radicado de la cola portal (ColasEstados).
 * - Fin de semana o festivo: verificación 1 a 1 de TODOS los casos, casos_activos / horas_no_habil
 *   (20) por hora: CPNU (ligera) en la cola de recolección y el portal aparte, en lotes de la cola
 *   portal (sin el canal de CPNU), primero el más viejo en cada fuente.
 * - Tope de CPNU: lo que cabe en una hora con un solo canal (CanalCpnu):
 *   floor(max(0, 3600 × USO_HORA − canal usado la hora anterior por los demás lotes) / t_caso),
 *   con t_caso = duracion_ms media de las revisiones ligeras correctas de las últimas 24 h
 *   (segundosPorCaso(); 6 s sin muestras), menos los casos de confirmación aún en cola (atraso).
 *   Si no alcanza, se encola la capacidad (al menos un caso) y queda un warning con el déficit (y
 *   otro con el atraso): nunca se omite en silencio.
 * - Un caso encolado no se vuelve a encolar hasta que su lote lo hace (RecolectarLote::hecho).
 * - Noche (confirmacion.horas_tardias, 01-05 de Bogotá): los casos de turno (RevisionTardias) leen
 *   la página de actuaciones, una vez por noche cada caso, en lotes TARDIAS: el que entra a la
 *   confirmación de la hora va en uno de ellos, y lo que sobra de la capacidad (después de la
 *   confirmación y del atraso) lee los demás. Cuentan como confirmación en el canal y en el atraso.
 *
 * El resultado queda en la caché (CLAVE_RESULTADO) para /plataforma/recolector.
 */
final class ConfirmacionContinua
{
    public const CLAVE_RESULTADO = 'confirmacion-continua:resultado';

    public const PREFIJO_DEFICIT = 'confirmacion-continua:deficit-maximo:';

    /** Fracción útil de cada hora del canal (margen por reinicios de workers); de ella se descuenta lo que usaron los demás lotes. */
    public const USO_HORA = 0.9;

    /** Revisiones ligeras correctas de CPNU en 24 h necesarias para usar la duración medida. */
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
     * Horas en que se reparte la revisión de todos los casos cada día. Hábil: horas_habil (24).
     * Fin de semana o festivo: horas_no_habil (20; la verificación 1 a 1 de todos los casos).
     */
    public static function horas(bool $habil): int
    {
        return max(1, (int) config($habil ? 'fuentes.confirmacion.horas_habil' : 'fuentes.confirmacion.horas_no_habil', $habil ? 24 : 20));
    }

    /** Mayor déficit por hora registrado en el día (Bogotá, Y-m-d); para el resumen diario. */
    public static function deficitMaximoDelDia(string $dia): int
    {
        return (int) Cache::get(self::PREFIJO_DEFICIT.$dia, 0);
    }

    /**
     * Segundos por caso de la revisión ligera de CPNU: promedio de duracion_ms de las revisiones
     * ligeras correctas de las últimas 24 h (incluye las que pasaron al camino completo y los
     * refrescos semanales: es el costo real por caso); con menos de MIN_MUESTRAS,
     * fuentes.confirmacion.segundos_por_caso (6 s).
     */
    public static function segundosPorCaso(): float
    {
        $f = Revision::query()->toBase()
            ->where('inicio', '>=', now()->subDay())
            ->where('fuente', 'cpnu')->where('modo', 'ligera')
            ->whereIn('resultado', ['ok', 'sin_cambios'])
            ->whereNotNull('duracion_ms')
            ->selectRaw('count(*) as n, avg(duracion_ms) as ms')
            ->first();
        if ((int) ($f->n ?? 0) < self::MIN_MUESTRAS) {
            return max(0.1, (float) config('fuentes.confirmacion.segundos_por_caso', 6));
        }

        return (float) $f->ms / 1000;
    }

    /**
     * Casos activos con una consulta correcta de CPNU (ok o sin_cambios) en las últimas 24 h: la meta
     * es el 100 %; el resto es el déficit (resumen diario y /plataforma/recolector).
     *
     * @return array{casos: int, revisados: int, porcentaje: float, deficit: int}
     */
    public static function cobertura24h(): array
    {
        $ids = app(PlanificadorRecoleccion::class)->casosConSeguimientoActivo();
        $revisados = 0;
        foreach (array_chunk($ids, 500) as $parte) {
            $revisados += Revision::query()->toBase()->whereIn('caso_id', $parte)->where('fuente', 'cpnu')
                ->whereIn('resultado', ['ok', 'sin_cambios'])->where('inicio', '>=', now()->subDay())
                ->distinct()->count('caso_id');
        }
        $casos = count($ids);

        return [
            'casos' => $casos,
            'revisados' => $revisados,
            'porcentaje' => $casos === 0 ? 100.0 : round(100 * $revisados / $casos, 1),
            'deficit' => $casos - $revisados,
        ];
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
        // Primero los casos con el refresco semanal vencido (con déficit, que no se queden atrás).
        $vencidos = RefrescoSemanal::casosVencidos($ids);
        $ordenados = $this->ordenar($ids, ['cpnu']);
        $enVencidos = array_flip($vencidos);
        $ordenados = [...array_values(array_filter($ordenados, fn (int $id) => isset($enVencidos[$id]))),
            ...array_values(array_filter($ordenados, fn (int $id) => ! isset($enVencidos[$id])))];
        $elegidos = array_slice(array_values(array_filter(
            $ordenados,
            fn (int $id) => ! Cache::has($clave($id)),
        )), 0, $cupo);
        // De noche, los casos de turno aún no leídos (RevisionTardias): el que entra a la confirmación
        // va en un lote TARDIAS (la lectura de la página incluye la revisión ligera) y la capacidad
        // que sobra lee los demás.
        $porLeer = $this->porLeerEstaNoche($ids);
        $enPorLeer = array_flip($porLeer ?? []);
        $conPagina = array_values(array_filter($elegidos, fn (int $id) => isset($enPorLeer[$id])));
        $marcarConfirmacion = fn (int $id) => Cache::put($clave($id), 1, now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1));
        // Hasta que el lote haga el caso (RecolectarLote::hecho); tope de seguridad.
        $this->encolar(array_values(array_diff($elegidos, $conPagina)), RecolectarLote::CONFIRMACION, $marcarConfirmacion);
        $this->encolar($conPagina, RecolectarLote::TARDIAS, function (int $id) use ($marcarConfirmacion) {
            $marcarConfirmacion($id);
            RevisionTardias::marcarLeido($id);
        });
        // Sin los de esta hora ni los aún pendientes en un lote de confirmación de otra hora (no se
        // consultan dos veces); en rueda, para que no se lean siempre los mismos. Llevan también la
        // clave de confirmación: son una revisión ligera y el lote suelta las dos.
        $enElegidos = array_flip($elegidos);
        $libre = max(0, max(1, $capacidad) - $atraso - count($elegidos));
        $extra = array_slice(array_values(array_filter(
            RevisionTardias::enRueda($porLeer ?? []),
            fn (int $id) => ! isset($enElegidos[$id]) && ! Cache::has($clave($id)),
        )), 0, $libre);
        $this->encolar($extra, RecolectarLote::TARDIAS, function (int $id) use ($marcarConfirmacion) {
            $marcarConfirmacion($id);
            RevisionTardias::marcarLeido($id);
        });
        if ($extra !== []) {
            RevisionTardias::avanzarRueda(end($extra));
        }
        $tardias = [
            'tardias_por_leer' => count($porLeer ?? []),
            'tardias_encoladas' => count($conPagina) + count($extra),
            'tardias_pendientes' => count($porLeer ?? []) - count($conPagina) - count($extra),
        ];

        // Fin de semana o festivo: el portal 1 a 1 de todos los casos, aparte (cola portal, sin el canal de CPNU).
        $portal = [];
        if (! $habil && $ids !== []) {
            $claveP = fn (int $id) => RecolectarLote::clavePendiente(RecolectarLote::PORTAL, $id);
            $portal = ColasEstados::portal(array_slice(array_values(array_filter(
                $this->ordenar($ids, ['portal']),
                fn (int $id) => ! Cache::has($claveP($id)),
            )), 0, $necesarios));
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
            'portal_encolados' => count($portal),
            'deficit' => $deficit,
            ...$tardias,
        ];
        Cache::forever(self::CLAVE_RESULTADO, $res);
        Cache::put(self::PREFIJO_DEFICIT.$dia, max($deficit, self::deficitMaximoDelDia($dia)), now()->addDays(7));

        if ($deficit > 0) {
            // Solo conteos. El dueño debe aumentar la capacidad (docs/runbook.md §8.3).
            Log::warning('Confirmación continua: los casos no caben en la capacidad por hora; no todos se revisarán hoy. Aumente la capacidad (docs/runbook.md §8.3).', [
                'casos' => count($ids),
                'habil' => $habil,
                'necesarios_por_hora' => $necesarios,
                'capacidad_por_hora' => $capacidad,
                'deficit_por_hora' => $deficit,
                'segundos_por_caso' => $res['segundos_por_caso'],
                'usado_otros_s' => $usadoOtros,
            ]);
        }
        $horasNoche = array_map('intval', (array) config('fuentes.confirmacion.horas_tardias', [1, 2, 3, 4, 5]));
        if ($tardias['tardias_pendientes'] > 0 && $horasNoche !== [] && $this->horaBogota() === max($horasNoche)) {
            // Solo conteos. Esos casos leen su página en su próximo turno (o en el refresco semanal).
            Log::warning('Actuaciones tardías: la capacidad de la noche no alcanzó para leer la página de todos los casos de turno.', $tardias);
        }
        if ($atraso > 0 && $cupo < min($necesarios, max(1, $capacidad))) {
            Log::warning('Confirmación continua con atraso: quedan lotes de horas anteriores en la cola; se encolan menos.', [
                'casos_en_cola' => $atraso,
                'encolados' => count($elegidos),
            ]);
        }

        return $res;
    }

    /**
     * Lotes de CPNU (revisión ligera) con ese propósito; $marcar(id) después de encolar cada lote.
     *
     * @param  list<int>  $ids
     */
    private function encolar(array $ids, string $proposito, \Closure $marcar): void
    {
        foreach (array_chunk($ids, max(1, (int) config('fuentes.recoleccion.lote', 10))) as $lote) {
            $pendiente = dispatch((new RecolectarLote($lote, ['cpnu']))->para($proposito));
            unset($pendiente); // encola aquí, antes de poner las claves
            array_map($marcar, $lote);
        }
    }

    /**
     * En una hora de la noche (confirmacion.horas_tardias), los casos con una instancia de turno
     * (RevisionTardias) cuya página aún no se leyó esta noche; de día, null.
     *
     * @param  list<int>  $ids
     * @return list<int>|null
     */
    private function porLeerEstaNoche(array $ids): ?array
    {
        if (! in_array($this->horaBogota(), array_map('intval', (array) config('fuentes.confirmacion.horas_tardias', [1, 2, 3, 4, 5])), true)) {
            return null;
        }

        return RevisionTardias::sinLeerHoy(RevisionTardias::casosDeTurno($ids));
    }

    private function horaBogota(): int
    {
        return (int) now()->setTimezone((string) config('app.display_timezone', 'America/Bogota'))->format('G');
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
            ->where(fn ($q) => $q->where('payload', 'like', '%"displayName":"RecolectarLote:'.RecolectarLote::CONFIRMACION.'"%')
                ->orWhere('payload', 'like', '%"displayName":"RecolectarLote:'.RecolectarLote::TARDIAS.'"%'))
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
