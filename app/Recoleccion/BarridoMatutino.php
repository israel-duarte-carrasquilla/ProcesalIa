<?php

namespace App\Recoleccion;

use App\Dominio\Calendario\CalendarioHabil;
use App\Models\Caso;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Models\Seguimiento;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Verificación de las 09:50 de los días hábiles (requisito del dueño: todos los casos revisados
 * entre las 08:00 y las 09:00). Desde el Plan 2c no hay barrido de todos los casos a las 08:00: lo
 * cubren las corridas de estados de las 08 y 09 (routes/console.php), por juzgado. Se verifica a
 * las 09:50 para ver también la corrida de las 09:00 y sus lotes por radicado.
 *
 * verificar() cuenta, en la ventana 08:00-09:50 de Bogotá:
 * - por juzgado (pendientes() del directorio), su resultado en la ventana (EstadosDelDia::enVentana):
 *   estado leído, sin estado, prefijo sin resultados, sin formato, fallido; o sin consultar
 *   (ninguna corrida registró nada en la ventana), sin prefijo y sin prefijo posible (títulos sin
 *   nombre del juzgado); estos dos nunca cubren: sus casos cuentan solo por radicado;
 * - cubierto por estado: todas las instancias seguidas del caso están en juzgados cuyo estado se
 *   leyó en la ventana (el caso aparece en él o, si no, consta que no tuvo providencia ese día) o
 *   cuya búsqueda respondió en la ventana que el juzgado no publicó estado (con prefijo al día y sin
 *   incidente del portal en la ventana: entonces una búsqueda vacía no prueba nada);
 *   y ningún radicado del caso queda sin despacho;
 * - cubierto por radicado: el resto, con una revisión correcta (ok o sin_cambios) del portal en la
 *   ventana y de CPNU del día (desde ColasEstados::desdeCpnuDelDia(08:00): CPNU va a lo sumo una vez
 *   al día por caso), o solo la de CPNU si el portal estuvo en incidente en la ventana;
 * - sin revisar: los demás. Si hay alguno, `critical` en el log, solo con conteos.
 *
 * Solo cuenta los casos seguidos desde antes de las 08:00 (casosActivosDesde()). El resultado
 * queda en la caché (CLAVE_RESULTADO) para /plataforma/recolector.
 */
final class BarridoMatutino
{
    public const ZONA = 'America/Bogota';

    /** Ventana de la garantía (Bogotá): de las 08:00 a la hora de la verificación (09:50). */
    public const HORA_DESDE = 8;

    public const CLAVE_RESULTADO = 'barrido-matutino:resultado';

    /** Juzgado con prefijo sin resultado de ninguna corrida hoy. */
    public const SIN_CONSULTAR = 'sin_consultar';

    /** Juzgado sin prefijo en el directorio: sus casos van por radicado. */
    public const SIN_PREFIJO = 'sin_prefijo';

    /** Juzgado que titula sus estados sin su nombre (sin prefijo posible): sus casos van por radicado. */
    public const SIN_PREFIJO_POSIBLE = 'sin_prefijo_posible';

    public const RESULTADOS = [
        EstadosDelDia::LEIDO, EstadosDelDia::SIN_ESTADO, EstadosDelDia::PREFIJO_VIEJO, EstadosDelDia::SIN_FORMATO,
        EstadosDelDia::FALLIDO, self::SIN_CONSULTAR, self::SIN_PREFIJO, self::SIN_PREFIJO_POSIBLE,
    ];

    public function __construct(private readonly DirectorioDespachos $directorio) {}

    /** Hora de la verificación (Bogotá): fin de la ventana de la garantía. */
    public const HORA_VERIFICACION = '09:50';

    /** ¿Día hábil entre las 08:00 y las 09:50 de Bogotá? (ColasEstados::portal() da prioridad a los que faltan). */
    public static function enVentana(?CarbonInterface $momento = null): bool
    {
        $m = Carbon::instance($momento ?? now())->setTimezone(self::ZONA);
        $hora = $m->format('H:i');

        return $hora >= sprintf('%02d:00', self::HORA_DESDE) && $hora < self::HORA_VERIFICACION
            && (new CalendarioHabil)->esHabil($m);
    }

    /** 08:00 de Bogotá del día en curso (en Bogotá), en UTC. */
    public static function inicioDeHoy(): Carbon
    {
        return now()->setTimezone(self::ZONA)->startOfDay()->setHour(self::HORA_DESDE)->utc();
    }

    /**
     * Casos con un seguimiento activo hoy que ya existía a las 08:00 y no cambió después (uno
     * creado o reactivado después no estaba en las corridas). Un cambio de alias después de las
     * 08:00 también lo deja fuera ese día, salvo que otra organización siga el caso desde antes.
     *
     * @return list<int>
     */
    private function casosActivosDesde(Carbon $desde): array
    {
        return Seguimiento::sinAislamiento()
            ->activoHoy()
            ->where('created_at', '<=', $desde)
            ->where('updated_at', '<=', $desde)
            ->distinct()
            ->orderBy('caso_id')
            ->pluck('caso_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return array<string, mixed> */
    public function verificar(): array
    {
        $desde = self::inicioDeHoy();
        $hasta = now();
        $fecha = $desde->copy()->setTimezone(self::ZONA)->format('Y-m-d');
        $ids = $this->casosActivosDesde($desde);

        // Durante un incidente del portal, una búsqueda vacía (sin estado) no prueba nada: no cubre.
        $portalCaido = $this->portalEnIncidente($desde, $hasta);
        $juzgados = array_fill_keys(self::RESULTADOS, 0);
        $porJuzgado = [];
        $cubre = [];
        foreach ($this->directorio->pendientes() as $d) {
            $r = match (true) {
                $d->tienePrefijo() => EstadosDelDia::enVentana($fecha, (int) $d->portal->id, $desde, $hasta) ?? self::SIN_CONSULTAR,
                $d->sinPrefijoPosible() => self::SIN_PREFIJO_POSIBLE,
                default => self::SIN_PREFIJO,
            };
            $juzgados[$r]++;
            if ($d->portal !== null) {
                $porJuzgado[(int) $d->portal->id] = $r;
            }
            $cubre[$d->despacho_nombre] = $r === EstadosDelDia::LEIDO || ($r === EstadosDelDia::SIN_ESTADO && ! $portalCaido);
        }
        ksort($porJuzgado);

        /** @var array<int, bool> $porEstado caso => todos sus juzgados lo cubren */
        $porEstado = [];
        foreach ($this->directorio->casosPorDespacho() as $nombre => $casos) {
            foreach ($casos as $caso) {
                $porEstado[$caso] = ($porEstado[$caso] ?? true) && ($cubre[$nombre] ?? false);
            }
        }
        $bases = $this->directorio->radicadosSinDespacho()->map(fn (string $r) => substr($r, 0, 21))->unique()->all();
        $conRadicadoSinDespacho = $bases === [] ? [] : array_flip(
            Caso::whereIn('radicado_base', $bases)->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $cubiertosPorEstado = 0;
        $resto = [];
        foreach ($ids as $id) {
            if (($porEstado[$id] ?? false) && ! isset($conRadicadoSinDespacho[$id])) {
                $cubiertosPorEstado++;
            } else {
                $resto[] = $id;
            }
        }
        $porRadicado = $this->revisadosPorRadicado($resto, $desde, $hasta, $portalCaido);
        $sinRevisar = count($resto) - $porRadicado;

        $res = [
            'fecha' => $fecha,
            'desde' => $desde->toIso8601String(),
            'ventana_desde' => $desde->copy()->setTimezone(self::ZONA)->format('H:i'),
            'ventana_hasta' => $hasta->copy()->setTimezone(self::ZONA)->format('H:i'),
            'verificado_at' => now()->toIso8601String(),
            'casos' => count($ids),
            'cubiertos_por_estado' => $cubiertosPorEstado,
            'cubiertos_por_radicado' => $porRadicado,
            'sin_revisar' => $sinRevisar,
            'a_tiempo' => $sinRevisar === 0,
            'juzgados' => $juzgados,
            'por_juzgado' => $porJuzgado,
        ];
        Cache::forever(self::CLAVE_RESULTADO, $res);

        if ($sinRevisar > 0) {
            // Solo conteos: nunca radicados, ids de casos ni nombres de juzgados.
            Log::critical('Verificación de las 09:50 (Bogotá): casos sin revisar entre las 08:00 y las 09:50.', [
                'fecha' => $fecha,
                'casos' => count($ids),
                'cubiertos_por_estado' => $cubiertosPorEstado,
                'cubiertos_por_radicado' => $porRadicado,
                'sin_revisar' => $sinRevisar,
                'juzgados' => $juzgados,
            ]);
        }

        return $res;
    }

    /**
     * Casos de $ids con una revisión por radicado correcta en la ventana: CPNU y portal (ok o
     * sin_cambios), o solo CPNU si el portal estuvo en incidente en algún momento de la ventana.
     *
     * @param  list<int>  $ids
     */
    private function revisadosPorRadicado(array $ids, Carbon $desde, Carbon $hasta, bool $portalCaido): int
    {
        $n = 0;
        foreach (array_chunk($ids, 500) as $parte) {
            $fuentes = [];
            // El portal, en la ventana; CPNU, la del día (ColasEstados::desdeCpnuDelDia(): CPNU a lo
            // sumo una vez al día por caso, la corrida de las 08:00 no la repite si ya se hizo).
            Revision::query()->toBase()->whereIn('caso_id', $parte)
                ->where(fn ($q) => $q->where(fn ($p) => $p->where('fuente', 'portal')->whereBetween('inicio', [$desde, $hasta]))
                    ->orWhere(fn ($c) => $c->where('fuente', 'cpnu')->whereBetween('inicio', [ColasEstados::desdeCpnuDelDia($desde), $hasta])))
                ->whereIn('resultado', ['ok', 'sin_cambios'])
                ->distinct()->get(['caso_id', 'fuente'])
                ->each(function ($f) use (&$fuentes) {
                    $fuentes[(int) $f->caso_id][$f->fuente] = true;
                });
            foreach ($fuentes as $deCaso) {
                if (isset($deCaso['cpnu']) && (isset($deCaso['portal']) || $portalCaido)) {
                    $n++;
                }
            }
        }

        return $n;
    }

    /** ¿Estuvo el portal en incidente en algún momento de la ventana? */
    private function portalEnIncidente(Carbon $desde, Carbon $hasta): bool
    {
        return IncidenteFuente::where('fuente', 'portal')->where('inicio_at', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('fin_at')->orWhere('fin_at', '>=', $desde))->exists();
    }
}
