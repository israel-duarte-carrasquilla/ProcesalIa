<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\EstadoFila;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Models\Seguimiento;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reparte la recolección en lotes para la cola y recolecta cada caso con un lock propio.
 *
 * - Solo se recolectan casos con al menos un seguimiento activo hoy (Bogotá).
 * - Una fuente con incidente abierto se salta (se pasa a recolectar() solo lo sano).
 * - Lock por caso ("recolectar-caso:{id}", 600 s): si otra corrida lo tiene, el caso se salta
 *   sin error; así dos corridas simultáneas no duplican filas ni eventos.
 * - Los lotes van a su propia cola (config fuentes.recoleccion.cola) para no frenar el correo.
 * - La recolección de todos los casos (manual) no encola si aún hay lotes en la cola (atraso).
 * - La recolección completa tras un incidente tiene antirrebote de ANTIRREBOTE_SEGUNDOS por fuente.
 * - Un lote no se consume por una fuente bloqueada: deja un lote de seguimiento (recolectarLote()).
 */
class PlanificadorRecoleccion
{
    public const LOCK_SEGUNDOS = 600;

    public const ANTIRREBOTE_SEGUNDOS = 1800;

    /** Tope de los lotes de seguimiento, desde el despacho del lote original. */
    public const HORAS_SEGUIMIENTO = 6;

    /** Espera del seguimiento de una fuente con incidente abierto. */
    public const ESPERA_INCIDENTE_MIN = 10;

    /** Espera del reintento único de un caso cuya búsqueda del portal se cortó (red, timeout, 5xx). */
    public const ESPERA_REINTENTO_MIN = 5;

    /** En la ventana, el reintento debe estar disponible antes de esta hora (Bogotá): la búsqueda tarda. */
    public const LIMITE_REINTENTO_VENTANA = '09:48';

    /** error_tipo de la revisión que deja un seguimiento abandonado. */
    public const OMITIDO = 'omitido';

    public const PREFIJO_SEGUIMIENTO = 'recoleccion-seguimiento:';

    /** Segundos de un lote tras los que no empieza otro caso (timeout del lote: 300 s). */
    public const PRESUPUESTO_LOTE_S = 240;

    /** Días hacia atrás (por fecha_estado) de las filas de estado que se resuelven tras consultar CPNU. */
    public const DIAS_FILAS_PENDIENTES = 10;

    public function __construct(
        private readonly ReconciliadorCaso $reconciliador,
        private readonly ResolverFilaEstado $resolver = new ResolverFilaEstado,
    ) {}

    /** @return list<int> ids de casos con seguimiento activo, en orden */
    public function casosConSeguimientoActivo(): array
    {
        return Seguimiento::sinAislamiento()
            ->activoHoy()
            ->distinct()
            ->orderBy('caso_id')
            ->pluck('caso_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Todos los casos (uso manual: `procesalia:recolectar` sin radicado; desde el Plan 2c ya no hay
     * recolección completa programada). No encola nada si quedan lotes pendientes (o en curso).
     *
     * @param  list<string>  $fuentes
     */
    public function despacharProgramada(array $fuentes = ReconciliadorCaso::FUENTES): int
    {
        $pendientes = $this->lotesPendientes();
        if ($pendientes > 0) {
            Log::warning('Recolección de todos los casos omitida: quedan lotes pendientes de la corrida anterior.', ['pendientes' => $pendientes]);

            return 0;
        }

        return $this->despacharLotes($fuentes);
    }

    /**
     * Recolección completa de una fuente al cerrar su incidente; a lo sumo una cada 30 min. No
     * se apila sobre lotes pendientes (incluidos los seguimientos ya disponibles): esos ya van a
     * consultar la fuente, y los seguimientos aún en espera saltan los casos ya consultados.
     */
    public function despacharRecuperacion(string $fuente): int
    {
        $pendientes = $this->lotesPendientes();
        if ($pendientes > 0) {
            Log::info("Recolección completa de {$fuente} omitida: quedan lotes pendientes en la cola.", ['pendientes' => $pendientes]);

            return 0;
        }
        if (! Cache::add("recoleccion-completa:{$fuente}", now()->getTimestamp(), self::ANTIRREBOTE_SEGUNDOS)) {
            Log::info("Recolección completa de {$fuente} omitida: ya se encoló una en los últimos 30 min.");

            return 0;
        }

        return $this->despacharLotes([$fuente]);
    }

    /**
     * Lotes en la cola de recolección (pendientes o en curso). Los de seguimiento cuentan solo si
     * ya están disponibles (esperan un worker): mientras esperan su hora no son atraso. Solo se
     * mide con la cola database.
     */
    public function lotesPendientes(): int
    {
        $seguimiento = '%"displayName":"'.RecolectarLote::NOMBRE_SEGUIMIENTO.'%';

        return $this->trabajosEnCola()?->where(fn (Builder $q) => $q->where('payload', 'not like', $seguimiento)
            ->orWhere('available_at', '<=', now()->getTimestamp()))->count() ?? 0;
    }

    /** Lotes de seguimiento en la cola (de una fuente o de todas). Solo con la cola database. */
    public function seguimientosPendientes(?string $fuente = null): int
    {
        return $this->seguimientosEnCola($fuente)?->count() ?? 0;
    }

    /** Hora en que el próximo seguimiento de la fuente queda disponible; null si no hay. */
    public function proximoSeguimiento(string $fuente): ?CarbonInterface
    {
        $ts = $this->seguimientosEnCola($fuente)?->min('available_at');

        return $ts === null ? null : Carbon::createFromTimestamp((int) $ts);
    }

    private function seguimientosEnCola(?string $fuente): ?Builder
    {
        return $this->trabajosEnCola()?->where('payload', 'like', '%"displayName":"'.RecolectarLote::NOMBRE_SEGUIMIENTO.($fuente ?? '').'%');
    }

    private function trabajosEnCola(): ?Builder
    {
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return null;
        }

        return DB::connection($cfg['connection'] ?? null)
            ->table($cfg['table'] ?? 'jobs')
            ->where('queue', (string) config('fuentes.recoleccion.cola', 'recoleccion'));
    }

    /**
     * Encola lotes con todos los casos con seguimiento activo. Devuelve cuántos lotes encoló.
     *
     * @param  list<string>  $fuentes
     */
    public function despacharLotes(array $fuentes = ReconciliadorCaso::FUENTES): int
    {
        if ($this->fuentesSanas($fuentes) === []) {
            return 0;
        }
        $tamano = max(1, (int) config('fuentes.recoleccion.lote', 10));
        $lotes = array_chunk($this->casosConSeguimientoActivo(), $tamano);
        foreach ($lotes as $ids) {
            RecolectarLote::dispatch($ids, array_values($fuentes));
        }

        return count($lotes);
    }

    /**
     * Recolecta un lote. Una fuente bloqueada (incidente abierto o enfriamiento de CPNU) no
     * consume el lote: se corren las demás y los casos quedan en un lote de seguimiento solo
     * con esa fuente, que espera a que venza el enfriamiento (o ESPERA_INCIDENTE_MIN si hay
     * incidente). Lo mismo para los casos que quedan sin CPNU por un límite a mitad del lote, y
     * para una falla de la búsqueda de CPNU por la fuente en sí (502, timeout, red) antes de que el
     * monitor abra un incidente: ni ese caso ni los siguientes le piden más a CPNU en el lote.
     *
     * $seguimiento: el lote es de seguimiento; se saltan las fuentes que el caso ya consultó
     * bien desde $origen (por ejemplo, en la corrida de cada hora).
     *
     * $prioritaria (Plan 2c, Task 4): sus seguimientos y los casos que otra corrida tiene tomados
     * vuelven a la cola prioritaria (nunca se pierden).
     *
     * $lote: el trabajo que corre (null en llamadas directas). Entre caso y caso se le pregunta
     * debeCeder(); si responde true, el lote se detiene y los casos que faltan van en una copia
     * (así el canal de CPNU queda libre para la cola prioritaria). Cada caso terminado se le anota
     * con hecho() (failed() no lo repite y suelta su clave de lote pendiente).
     *
     * Tras consultar bien CPNU para un caso, sus filas de estado pendientes se resuelven
     * (resolverFilasPendientes()).
     *
     * @param  list<int>  $casoIds
     * @param  list<string>  $fuentes
     * @return array{recolectados: int, saltados: int}
     */
    public function recolectarLote(array $casoIds, array $fuentes, ?CarbonInterface $origen = null, bool $seguimiento = false, bool $prioritaria = false, ?RecolectarLote $lote = null): array
    {
        $out = ['recolectados' => 0, 'saltados' => 0];
        $origen ??= now();
        $pedidas = array_values(array_intersect(ReconciliadorCaso::FUENTES, $fuentes));
        $bloqueos = $this->bloqueos($pedidas);
        $sanas = array_values(array_diff($pedidas, array_keys($bloqueos)));

        $casos = Caso::whereIn('id', $casoIds)->orderBy('id')->get()->values();
        /** @var array<string, array<int, true>> $pendientes fuente => casos para el seguimiento */
        $pendientes = [];
        $cortesPortal = 0;
        /** @var list<int> $tomados casos prioritarios que otra corrida tenía tomados */
        $tomados = [];
        $inicio = now();
        foreach ($casos as $i => $caso) {
            // Presupuesto de tiempo: el lote (timeout 300 s) no empieza otro caso pasados
            // PRESUPUESTO_LOTE_S; los que faltan van en una copia (mismo propósito, cola y origen).
            if ($i > 0 && $lote !== null && $inicio->diffInSeconds(now(), true) >= self::PRESUPUESTO_LOTE_S) {
                $resto = $casos->slice($i)->map(fn (Caso $c) => (int) $c->id)->values()->all();
                dispatch($lote->copia($resto, 0));
                Log::info('Lote de recolección detenido por tiempo: el resto va en otro lote.', ['casos_restantes' => count($resto)]);

                break;
            }
            if ($i > 0 && $lote?->debeCeder()) {
                $resto = $casos->slice($i)->map(fn (Caso $c) => (int) $c->id)->values()->all();
                dispatch($lote->copia($resto, RecolectarLote::ESPERA_CEDE));
                Log::info('Lote de recolección detenido: cede el canal de CPNU a la cola prioritaria.', ['casos_restantes' => count($resto)]);

                break;
            }
            $id = (int) $caso->id;
            $necesita = $seguimiento ? $this->sinConsultarDesde($id, $pedidas, $origen) : $pedidas;
            foreach (array_keys($bloqueos) as $f) {
                if (in_array($f, $necesita, true)) {
                    $pendientes[$f][$id] = true;
                }
            }
            $deCaso = array_values(array_intersect($sanas, $necesita));
            if ($deCaso === []) {
                $lote?->hecho($id);

                continue;
            }
            // Si CPNU se limita a mitad del lote, el reconciliador no le pide nada más y deja a cada
            // caso restante una revisión 'limitado' ("omitido por límite de CPNU").
            $lote?->enCurso($id);
            $r = $this->recolectarCaso($caso, $deCaso, $lote?->ligera ?? false, $prioritaria, $lote?->leePagina() ?? false);
            if ($r === null) {
                $out['saltados']++;
                if ($prioritaria) {
                    $tomados[] = $id;
                }
                $lote?->hecho($id);

                continue;
            }
            $out['recolectados']++;
            if (in_array('cpnu', $deCaso, true) && self::quedoLimitado($r)) {
                $pendientes['cpnu'][$id] = true;
                $bloqueos['cpnu'] ??= LimiteCpnu::hasta() ?? now()->addMinutes(max(1, (int) config('fuentes.cpnu.enfriamiento_min', 15)));
            }
            // Falla de la fuente sin incidente aún (502, timeout, red): no se le pide nada más en
            // este lote; este caso y los siguientes van al seguimiento en ESPERA_INCIDENTE_MIN.
            foreach (array_keys($r->fuentesConFalla) as $f) {
                if (in_array($f, $sanas, true) && ! isset($bloqueos[$f])) {
                    $pendientes[$f][$id] = true;
                    $bloqueos[$f] = now()->addMinutes(self::ESPERA_INCIDENTE_MIN);
                    $sanas = array_values(array_diff($sanas, [$f]));
                }
            }
            // Corte de la búsqueda del portal (red, timeout, 5xx). El primero del lote es puntual (una
            // búsqueda lenta no es el portal caído): ese caso se reintenta una vez, ya mismo (si el
            // lote muere después por timeout, el reintento no se pierde), y el lote sigue. Desde el
            // segundo, el portal se trata como con falla: este caso y los siguientes, al seguimiento.
            if (isset($r->reintentar['portal']) && in_array('portal', $sanas, true)) {
                if (++$cortesPortal === 1) {
                    if (! $seguimiento) {
                        $this->reintentarPortal($id, $origen);
                    }
                } else {
                    $pendientes['portal'][$id] = true;
                    $bloqueos['portal'] = now()->addMinutes(self::ESPERA_INCIDENTE_MIN);
                    $sanas = array_values(array_diff($sanas, ['portal']));
                }
            }
            if (in_array('cpnu', $deCaso, true) && ! $r->tieneErrores('cpnu')) {
                $this->resolverFilasPendientes($id);
            }
            $lote?->hecho($id);
        }

        foreach ($pendientes as $fuente => $ids) {
            if ($ids !== []) {
                $this->despacharSeguimiento(array_keys($ids), $fuente, $bloqueos[$fuente], $origen, $prioritaria, $lote);
            }
        }
        if ($tomados !== []) {
            dispatch($lote?->copia($tomados, RecolectarLote::ESPERA_CEDE) ?? RecolectarLote::resto($tomados, $fuentes, $origen->getTimestamp(), $seguimiento, true));
        }

        return $out;
    }

    /**
     * ResolverFilaEstado para las filas de estado del caso aún sin confirmar por CPNU, de los
     * últimos DIAS_FILAS_PENDIENTES días (Plan 2c, Task 4): sube por_revisar a automatica o
     * automatica_media según las reglas. Una falla se reporta y no detiene el lote.
     */
    public function resolverFilasPendientes(int $casoId): void
    {
        $desde = now((string) config('app.display_timezone'))->subDays(self::DIAS_FILAS_PENDIENTES)->toDateString();
        $filas = EstadoFila::where('caso_id', $casoId)->whereNull('confirmada_cpnu_at')
            ->where('fecha_estado', '>=', $desde)->orderBy('id')->get();
        foreach ($filas as $fila) {
            try {
                $this->resolver->resolver($fila);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Reintento único de un caso cuya búsqueda del portal se cortó: un seguimiento de solo portal en
     * ESPERA_REINTENTO_MIN, en las colas del portal (nunca en la prioritaria: no frena a CPNU),
     * portal-ventana si cae dentro de la ventana de la garantía (08:00-09:50 hábil; ahí la espera se
     * acorta para llegar antes de las 09:48) y si no portal. Si pasaría del tope de
     * HORAS_SEGUIMIENTO, no se reintenta (el caso ya tiene su revisión de error; sin abandono).
     */
    public function reintentarPortal(int $casoId, CarbonInterface $origen): void
    {
        $espera = self::ESPERA_REINTENTO_MIN;
        if (BarridoMatutino::enVentana()) {
            $limite = now()->setTimezone(BarridoMatutino::ZONA)->setTimeFromTimeString(self::LIMITE_REINTENTO_VENTANA);
            $antes = (int) floor(now()->diffInMinutes($limite, false));
            if ($antes >= 1) {
                $espera = min($espera, $antes);
            }
        }
        $hasta = now()->addMinutes($espera);
        if ($hasta->gt($origen->copy()->addHours(self::HORAS_SEGUIMIENTO))) {
            return;
        }
        $ttl = $hasta->copy()->addHours(RecolectarLote::HORAS_DE_ESPERA)->addMinutes(10);
        if (! Cache::add(self::claveSeguimiento('portal', $casoId), $hasta->getTimestamp(), $ttl)) {
            return; // ya tiene un seguimiento del portal pendiente
        }
        $seg = new RecolectarLote([$casoId], ['portal'], $origen->getTimestamp(), $hasta->getTimestamp());
        $seg->onQueue(BarridoMatutino::enVentana($hasta) ? RecolectarLote::colaPortalVentana() : RecolectarLote::colaPortal());
        dispatch($seg->delay($hasta));
    }

    /**
     * Lote de seguimiento con una sola fuente, disponible desde $hasta. Sin duplicados: un caso
     * que ya tiene un seguimiento pendiente de esa fuente (y de esa cola) no se vuelve a encolar.
     * Si $hasta pasa de HORAS_SEGUIMIENTO desde el despacho original, se abandona: report()
     * (warning) y una revisión 'error'/'omitido' por caso. El de un lote prioritario va a la cola
     * prioritaria (y al correr resuelve las filas de estado del caso); el de un lote de la cola
     * portal ($lote), a la cola portal (el de un lote de portal-ventana, a portal-ventana si $hasta
     * cae aún dentro de la ventana); el de un lote ligero, ligero.
     *
     * @param  list<int>  $casoIds
     */
    public function despacharSeguimiento(array $casoIds, string $fuente, CarbonInterface $hasta, CarbonInterface $origen, bool $prioritaria = false, ?RecolectarLote $lote = null): void
    {
        if ($hasta->gt($origen->copy()->addHours(self::HORAS_SEGUIMIENTO))) {
            $this->abandonar($casoIds, $fuente);

            return;
        }
        // La clave dura lo que puede esperar el seguimiento (incluida la espera por puesto); el
        // seguimiento la borra al empezar a correr.
        $ttl = $hasta->copy()->addHours(RecolectarLote::HORAS_DE_ESPERA)->addMinutes(10);
        $nuevos = array_values(array_filter(
            $casoIds,
            fn (int $id) => Cache::add(self::claveSeguimiento($fuente, $id, $prioritaria), $hasta->getTimestamp(), $ttl),
        ));
        if ($nuevos === []) {
            return;
        }
        $seg = new RecolectarLote($nuevos, [$fuente], $origen->getTimestamp(), $hasta->getTimestamp());
        // El de un lote ligero sigue ligero y el de uno nocturno sigue leyendo la página de
        // actuaciones (sin propósito: no suelta claves de "lote pendiente" de lotes más nuevos); el
        // de un lote de la cola portal vuelve a esa cola.
        $seg->ligera = ($lote?->ligera ?? false) && ! $prioritaria;
        $seg->revisarPagina = ! $prioritaria && ($lote?->leePagina() ?? false);
        if ($prioritaria) {
            $seg->prioritaria = true;
            $seg->onQueue(RecolectarLote::COLA_PRIORITARIA);
        } elseif ($lote?->enColaPortal()) {
            // El de un lote de la ventana (08:00-09:50) que corre todavía dentro de ella vuelve a
            // portal-ventana: el worker del portal lo atiende antes que lo que sobró de las 07:00.
            $seg->onQueue($lote->queue === RecolectarLote::colaPortalVentana() && BarridoMatutino::enVentana($hasta)
                ? RecolectarLote::colaPortalVentana() : RecolectarLote::colaPortal());
        }
        dispatch($seg->delay($hasta));
        Log::info("Lote de seguimiento de {$fuente} encolado.", ['casos' => count($nuevos), 'disponible_desde' => $hasta->toIso8601String(), 'prioritaria' => $prioritaria]);
    }

    public static function claveSeguimiento(string $fuente, int $casoId, bool $prioritaria = false): string
    {
        return self::PREFIJO_SEGUIMIENTO.($prioritaria ? 'prioritaria:' : '')."{$fuente}:{$casoId}";
    }

    /**
     * Lote que falló y pasó el tope de HORAS_SEGUIMIENTO: se abandona en cada fuente (warning y
     * revisión 'omitido' por caso), como un seguimiento agotado.
     *
     * @param  list<int>  $casoIds
     * @param  list<string>  $fuentes
     */
    public function abandonarLote(array $casoIds, array $fuentes): void
    {
        foreach (array_values(array_intersect(ReconciliadorCaso::FUENTES, $fuentes)) as $fuente) {
            $this->abandonar($casoIds, $fuente);
        }
    }

    /** @param  list<int>  $casoIds */
    private function abandonar(array $casoIds, string $fuente): void
    {
        report(new SeguimientoAgotado($fuente, count($casoIds)));
        foreach ($casoIds as $id) {
            Revision::create([
                'fuente' => $fuente,
                'caso_id' => $id,
                'inicio' => now(),
                'duracion_ms' => 0,
                'resultado' => 'error',
                'error_tipo' => self::OMITIDO,
                'error_mensaje' => "Sin consultar: {$fuente} no estuvo disponible en las ".self::HORAS_SEGUIMIENTO.' h siguientes al despacho del lote.',
            ]);
        }
    }

    /**
     * Fuentes pedidas que no se pueden consultar ahora, con la hora desde la que se reintenta.
     *
     * @param  list<string>  $fuentes
     * @return array<string, CarbonInterface>
     */
    private function bloqueos(array $fuentes): array
    {
        $caidas = IncidenteFuente::fuentesCaidas();
        $out = [];
        foreach ($fuentes as $f) {
            if (in_array($f, $caidas, true)) {
                $out[$f] = now()->addMinutes(self::ESPERA_INCIDENTE_MIN);
            } elseif ($f === 'cpnu' && LimiteCpnu::activo()) {
                Log::info('Recolección sin CPNU: enfriamiento por límite de CPNU (403/429) en curso.');
                $out[$f] = LimiteCpnu::hasta() ?? now()->addMinutes(self::ESPERA_INCIDENTE_MIN);
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $fuentes
     * @return list<string> las que el caso no consultó bien (ok o sin_cambios) desde $desde
     */
    private function sinConsultarDesde(int $casoId, array $fuentes, CarbonInterface $desde): array
    {
        $hechas = Revision::where('caso_id', $casoId)->whereIn('fuente', $fuentes)
            ->whereIn('resultado', ['ok', 'sin_cambios'])->where('inicio', '>=', $desde)
            ->distinct()->pluck('fuente')->all();

        return array_values(array_diff($fuentes, $hechas));
    }

    private static function quedoLimitado(ResultadoRecoleccion $r): bool
    {
        foreach ($r->errores['cpnu'] ?? [] as $e) {
            if ($e['tipo'] === ErrorFuente::LIMITADO) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recolecta un caso con las fuentes dadas (ya filtradas). null si otra corrida tiene el lock.
     *
     * @param  list<string>  $fuentes
     * @param  bool  $ligera  revisión ligera de CPNU (Task 11)
     * @param  bool  $prioritaria  caso que apareció en un estado: actuaciones nuevas siempre
     * @param  bool  $revisarPagina  lote nocturno de actuaciones tardías (RevisionTardias)
     */
    public function recolectarCaso(Caso $caso, array $fuentes, bool $ligera = false, bool $prioritaria = false, bool $revisarPagina = false): ?ResultadoRecoleccion
    {
        $lock = Cache::lock("recolectar-caso:{$caso->id}", self::LOCK_SEGUNDOS);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $this->reconciliador->recolectar($caso, app(ClienteCpnu::class), app(ClientePortal::class), $fuentes, $ligera, $prioritaria, $revisarPagina);
        } finally {
            $lock->release();
        }
    }

    /**
     * Quita CPNU mientras dure el enfriamiento por límite (LimiteCpnu); el portal sigue.
     *
     * @param  list<string>  $fuentes
     * @return list<string>
     */
    public function sinCpnuSiLimitada(array $fuentes): array
    {
        if (! in_array('cpnu', $fuentes, true) || ! LimiteCpnu::activo()) {
            return $fuentes;
        }
        Log::info('Recolección sin CPNU: enfriamiento por límite de CPNU (403/429) en curso.');

        return array_values(array_diff($fuentes, ['cpnu']));
    }

    /**
     * @param  list<string>  $fuentes
     * @return list<string> las pedidas que no tienen incidente abierto
     */
    public function fuentesSanas(array $fuentes): array
    {
        $caidas = IncidenteFuente::fuentesCaidas();

        return array_values(array_filter(
            array_intersect(ReconciliadorCaso::FUENTES, $fuentes),
            fn (string $f) => ! in_array($f, $caidas, true),
        ));
    }
}
