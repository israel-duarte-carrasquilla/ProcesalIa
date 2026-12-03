<?php

namespace App\Presentacion;

use App\Fuentes\Cpnu\RitmoCpnu;
use App\Jobs\RecolectarLote;
use App\Models\DespachoPortal;
use App\Models\Seguimiento;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\ConfirmacionContinua;
use App\Recoleccion\DespachoPendiente;
use App\Recoleccion\DirectorioDespachos;
use App\Recoleccion\ResumenCorrida;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tarjetas del Plan 2c en /plataforma/recolector: corridas de estados, colas, por revisar,
 * capacidad y directorio de juzgados. Solo conteos y horas; el directorio muestra nombres de
 * juzgados (públicos), nunca radicados ni cuántos casos tiene cada juzgado. Un número fijo de
 * consultas, sin importar cuántos casos, juzgados o corridas haya.
 */
final class LectorEstadosRecolector
{
    public const JUZGADOS_POR_PAGINA = 25;

    public const PAGINA_JUZGADOS = 'juzgados';

    /** Estados del directorio (todos menos AL_DIA son los que hay que atender). */
    public const AL_DIA = 'al_dia';

    public const SIN_PREFIJO = 'sin_prefijo';

    public const SIN_PREFIJO_POSIBLE = 'sin_prefijo_posible';

    public const SIN_FORMATO = 'sin_formato';

    public const VENCIDO = 'vencido';

    public const NOMBRES = [
        self::AL_DIA => 'Con prefijo al día',
        self::SIN_PREFIJO => 'Sin prefijo',
        self::SIN_PREFIJO_POSIBLE => 'Sin prefijo posible (títulos sin nombre; por radicado en cada corrida)',
        self::SIN_FORMATO => 'Sin formato',
        self::VENCIDO => 'Prefijo vencido',
    ];

    public function __construct(private readonly DirectorioDespachos $directorio) {}

    /** @return array<string, mixed> */
    public function resumen(): array
    {
        return [
            'corridas' => $this->corridas(),
            'colas' => $this->colas(),
            'porRevisar' => $this->porRevisar(),
            'capacidad' => $this->capacidad(),
            'directorio' => $this->directorio(),
        ];
    }

    /** @return array{ultima: ?ResumenCorrida, hoy: list<ResumenCorrida>} */
    private function corridas(): array
    {
        return [
            'ultima' => ResumenCorrida::ultima(),
            'hoy' => ResumenCorrida::delDia(now()->setTimezone('America/Bogota')->format('Y-m-d')),
        ];
    }

    /**
     * Por cola: trabajos pendientes (incluye los en curso y los aún no disponibles), en curso, la
     * espera del más antiguo disponible y sin tomar, y los fallidos de las últimas 24 h. Solo con
     * la cola database (si no, filas = null). Más el canal de CPNU.
     *
     * @return array{filas: ?list<array{cola: string, pendientes: int, en_curso: int, espera_s: ?int, fallidos_24h: int}>, canal_desde: ?CarbonInterface}
     */
    private function colas(): array
    {
        $nombres = array_values(array_unique([
            'default',
            (string) config('fuentes.recoleccion.cola', 'recoleccion'),
            (string) config('fuentes.estados.cola', 'estados'),
            RecolectarLote::COLA_PRIORITARIA,
            RecolectarLote::colaPortal(),
            RecolectarLote::colaPortalVentana(),
        ]));
        $canal = CanalCpnu::ocupadoDesde();
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return ['filas' => null, 'canal_desde' => $canal];
        }
        $ahora = now()->getTimestamp();
        $trabajos = DB::connection($cfg['connection'] ?? null)->table($cfg['table'] ?? 'jobs')
            ->whereIn('queue', $nombres)
            ->groupBy('queue')
            ->selectRaw('queue, count(*) as pendientes, sum(case when reserved_at is not null then 1 else 0 end) as en_curso, '
                .'min(case when reserved_at is null and available_at <= ? then available_at end) as mas_antiguo', [$ahora])
            ->get()->keyBy('queue');
        $fallidos = DB::connection(config('queue.failed.database'))
            ->table((string) config('queue.failed.table', 'failed_jobs'))
            ->whereIn('queue', $nombres)
            ->where('failed_at', '>=', now()->subDay())
            ->groupBy('queue')
            ->selectRaw('queue, count(*) as total')
            ->pluck('total', 'queue');

        return [
            'filas' => array_map(function (string $cola) use ($trabajos, $fallidos, $ahora) {
                $t = $trabajos->get($cola);

                return [
                    'cola' => $cola,
                    'pendientes' => (int) ($t->pendientes ?? 0),
                    'en_curso' => (int) ($t->en_curso ?? 0),
                    'espera_s' => isset($t->mas_antiguo) ? max(0, $ahora - (int) $t->mas_antiguo) : null,
                    'fallidos_24h' => (int) ($fallidos[$cola] ?? 0),
                ];
            }, $nombres),
            'canal_desde' => $canal,
        ];
    }

    /**
     * Filas por revisar (caso_publicacion y estado_filas): cuántas, edad de la más antigua y
     * cuántas llevan más de 24 h. Solo conteos.
     *
     * @return array{publicaciones: array{total: int, antigua_s: ?int, viejas: int}, filas: array{total: int, antigua_s: ?int, viejas: int}, viejas: int}
     */
    private function porRevisar(): array
    {
        $contar = function (string $tabla) {
            $f = DB::table($tabla)->where('asignacion', 'por_revisar')
                ->selectRaw('count(*) as total, min(created_at) as antigua, sum(case when created_at < ? then 1 else 0 end) as viejas', [now()->subDay()])
                ->first();

            return [
                'total' => (int) ($f->total ?? 0),
                'antigua_s' => empty($f->antigua) ? null : max(0, (int) Carbon::parse($f->antigua)->diffInSeconds(now(), true)),
                'viejas' => (int) ($f->viejas ?? 0),
            ];
        };
        $pub = $contar('caso_publicacion');
        $filas = $contar('estado_filas');

        return ['publicaciones' => $pub, 'filas' => $filas, 'viejas' => $pub['viejas'] + $filas['viejas']];
    }

    /**
     * Capacidad diaria de la confirmación continua en un día hábil, con el mismo cálculo de
     * ConfirmacionContinua::tamano() (t_caso medido de las revisiones ligeras y canal usado por los
     * demás lotes la hora anterior). Meta: todos los casos cada día. Más el ritmo adaptativo de CPNU
     * (pausa actual, latencia media, capacidad estimada 86400 × 0,9 / (pausa + latencia)) y la
     * cobertura de las últimas 24 h.
     *
     * @return array<string, mixed>
     */
    private function capacidad(): array
    {
        $casos = Seguimiento::sinAislamiento()->activoHoy()->distinct()->count('caso_id');
        $segundos = ConfirmacionContinua::segundosPorCaso();
        $usado = CanalCpnu::usoEnHora(now()->subHour(), CanalCpnu::OTROS);
        ['capacidad' => $porHora] = ConfirmacionContinua::tamano($casos, true, $segundos, $usado);
        $capacidadDia = $porHora * ConfirmacionContinua::horas(true);

        return [
            'casos' => $casos,
            'necesarios_dia' => $casos,
            'capacidad_dia' => $capacidadDia,
            'deficit_dia' => max(0, $casos - $capacidadDia),
            'segundos_por_caso' => round($segundos, 1),
            'pausa_ms' => RitmoCpnu::pausaMs(),
            'latencia_ms' => RitmoCpnu::latenciaMs(),
            'capacidad_ritmo_dia' => RitmoCpnu::capacidadDiaria(),
            'cobertura' => ConfirmacionContinua::cobertura24h(),
        ];
    }

    /**
     * Juzgados con casos seguidos hoy, por estado (más cuántos tienen prefijos alternos), y la
     * tabla paginada de los que no están al día: nombre, estado, último estado y último intento.
     *
     * @return array{conteos: array<string, int>, alternos: int, total: int, por_atender: LengthAwarePaginator}
     */
    private function directorio(): array
    {
        $hoy = now()->setTimezone((string) config('app.display_timezone'))->format('Y-m-d');
        $limite = DespachoPortal::limiteVigencia($hoy);
        $conteos = array_fill_keys(array_keys(self::NOMBRES), 0);
        $alternos = 0;
        $porAtender = [];
        foreach ($this->directorio->pendientes() as $d) {
            /** @var DespachoPendiente $d */
            $estado = match (true) {
                $d->sinPrefijoPosible() => self::SIN_PREFIJO_POSIBLE,
                ! $d->tienePrefijo() => self::SIN_PREFIJO,
                $d->portal->sinFormatoVigente() => self::SIN_FORMATO,
                $d->portal->prefijoVencido($limite) => self::VENCIDO,
                default => self::AL_DIA,
            };
            $conteos[$estado]++;
            if ($d->tienePrefijo() && ! empty($d->portal->prefijos_alternos)) {
                $alternos++;
            }
            if ($estado !== self::AL_DIA) {
                $porAtender[] = [
                    'nombre' => $d->despacho_nombre,
                    'estado' => $estado,
                    'ultimo_estado' => $d->portal?->ultimo_estado_fecha,
                    'ultimo_intento' => $d->portal?->ultimo_intento_at,
                ];
            }
        }
        $orden = array_flip(array_keys(self::NOMBRES));
        usort($porAtender, fn ($a, $b) => [$orden[$a['estado']], $a['nombre']] <=> [$orden[$b['estado']], $b['nombre']]);
        $pagina = LengthAwarePaginator::resolveCurrentPage(self::PAGINA_JUZGADOS);
        $paginador = new LengthAwarePaginator(
            array_slice($porAtender, ($pagina - 1) * self::JUZGADOS_POR_PAGINA, self::JUZGADOS_POR_PAGINA),
            count($porAtender),
            self::JUZGADOS_POR_PAGINA,
            $pagina,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => self::PAGINA_JUZGADOS],
        );

        return ['conteos' => $conteos, 'alternos' => $alternos, 'total' => array_sum($conteos), 'por_atender' => $paginador->withQueryString()];
    }
}
