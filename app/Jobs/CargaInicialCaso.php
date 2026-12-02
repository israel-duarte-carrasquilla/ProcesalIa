<?php

namespace App\Jobs;

use App\Fuentes\Portal\ClientePortal;
use App\Models\Caso;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Models\Seguimiento;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\CargaInicialEstados;
use App\Recoleccion\ColasEstados;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\TurnoCargaInicial;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Historial completo de un caso recién registrado (Plan 2c, Task 10; pedido del dueño: cada caso
 * nuevo trae todo su historial de estados). Cola propia `carga_inicial` (worker
 * procesalia-carga-inicial, docs/runbook.md §8.6), un caso a la vez (TurnoCargaInicial).
 *
 * Prioridad MENOR que la prioritaria y la confirmación: no toma el canal de CPNU si hay un lote
 * prioritario o de recolección esperando (CanalCpnu::otrosEsperando()) y lo intenta de nuevo en
 * ESPERA_CEDE s, sin soltar el turno. Su tiempo en el canal se anota aparte
 * (CanalCpnu::CARGA_INICIAL): la confirmación no lo descuenta de su capacidad, porque le cede.
 * Pausa diaria de 07:00 a 10:00 de Bogotá; interruptores CARGA_INICIAL_ACTIVA y RECOLECCION_ACTIVA
 * (salvo registro manual): el trabajo devuelve el caso a pendientes y termina sin trabajar.
 *
 * Dos fases:
 * 1. FASE_COMPLETA: la reconciliación de siempre con las dos fuentes (PlanificadorRecoleccion, con
 *    sus seguimientos prioritarios si una fuente está bloqueada): CPNU con todas sus instancias,
 *    actuaciones y documentos hasta los topes, y la búsqueda por radicado de todas las páginas.
 * 2. FASE_ESTADOS (solo portal): espera a que CPNU y la búsqueda del portal hayan respondido bien
 *    desde el origen (cada ESPERA_FUENTES_MIN, hasta HORAS_SEGUIMIENTO) y lee los estados del caso
 *    (CargaInicialEstados) con tope de PDFs y de tiempo por corrida; el resto sigue en una
 *    continuación con retraso (cursor por publicación, guardado también en el turno).
 *
 * Todo lo que guarda es carga inicial (el Plan 4 no avisa por el historial). Tiempo: timeout 290 s
 * (< --timeout=300 del worker); la fase de estados no empieza otra descarga pasado presupuesto_s.
 */
class CargaInicialCaso implements ShouldQueue
{
    use Queueable;

    public const FASE_COMPLETA = 'completa';

    public const FASE_ESTADOS = 'estados';

    /** La fase de estados espera a CPNU y a la búsqueda del portal cada tantos minutos. */
    public const ESPERA_FUENTES_MIN = 10;

    /** Cede el canal de CPNU a la prioritaria o la confirmación y lo intenta de nuevo en estos segundos. */
    public const ESPERA_CEDE = 30;

    /** Una falla vuelve en estos minutos (saltando el estado que se estaba leyendo). */
    public const ESPERA_FALLA_MIN = 5;

    private const PREFIJO_EN_CURSO = 'carga-inicial:en-curso:';

    public int $timeout = 290;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public string $fase = self::FASE_COMPLETA;

    /** Timestamp del inicio de la carga (tope de las esperas y continuaciones). */
    public int $origen;

    /** Cursor de la fase de estados: id de la última publicación hecha. */
    public int $despuesDe = 0;

    public string $corridaId = '';

    public function __construct(public int $casoId, ?int $origen = null)
    {
        $this->origen = $origen ?? now()->getTimestamp();
        $this->corridaId = bin2hex(random_bytes(8));
        $this->onQueue(self::cola());
    }

    public static function cola(): string
    {
        return (string) config('fuentes.carga_inicial.cola', 'carga_inicial');
    }

    /**
     * Anota la carga inicial de estos casos (una vez por caso) y encola el primero si el turno está
     * libre. $manual: registro uno a uno por el formulario (va antes y corre aunque
     * RECOLECCION_ACTIVA esté apagada). Devuelve los anotados ahora.
     *
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    public static function solicitar(array $casoIds, bool $manual = false): array
    {
        return TurnoCargaInicial::encolar($casoIds, $manual);
    }

    public function displayName(): string
    {
        return 'CargaInicialCaso:'.$this->fase;
    }

    public function handle(PlanificadorRecoleccion $planificador, CargaInicialEstados $estados, ClientePortal $portal): void
    {
        if (! TurnoCargaInicial::tieneTurno($this->casoId, $this->corridaId)) {
            return; // viejo, duplicado o devuelto: el turno lo tiene otra ficha
        }
        if (! TurnoCargaInicial::puedeCorrerCaso($this->casoId)) {
            // Interruptor apagado o pausa de 07:00-10:00: queda pendiente con su fase y cursor.
            TurnoCargaInicial::devolver($this->casoId, $this->fase, $this->despuesDe);

            return;
        }
        TurnoCargaInicial::latido($this->casoId);
        $caso = Caso::find($this->casoId);
        if ($caso === null || ! Seguimiento::sinAislamiento()->where('caso_id', $caso->id)->activoHoy()->exists()) {
            TurnoCargaInicial::terminar($this->casoId);

            return;
        }
        if ($this->fase === self::FASE_COMPLETA) {
            $this->completa($planificador, $caso);

            return;
        }
        $this->leerEstados($estados, $portal, $caso);
    }

    private function completa(PlanificadorRecoleccion $planificador, Caso $caso): void
    {
        // Menor prioridad: con la prioritaria o la confirmación esperando, no toma el canal; con la
        // corrida de estados esperando, tampoco el portal.
        $canal = CanalCpnu::otrosEsperando() || ColasEstados::estadosEsperando() ? null : CanalCpnu::tomar($this->timeout + 30);
        if ($canal === null) {
            $this->continuar(self::FASE_COMPLETA, 0, self::ESPERA_CEDE);

            return;
        }
        $t0 = now()->getTimestamp();
        try {
            $planificador->recolectarLote([(int) $caso->id], ReconciliadorCaso::FUENTES, Carbon::createFromTimestamp($this->origen), false, true);
        } finally {
            CanalCpnu::soltar($canal);
            CanalCpnu::registrarUso(CanalCpnu::CARGA_INICIAL, now()->getTimestamp() - $t0);
        }
        $this->continuar(self::FASE_ESTADOS, 0, 0);
    }

    private function leerEstados(CargaInicialEstados $estados, ClientePortal $portal, Caso $caso): void
    {
        // La corrida de estados va primero en el portal.
        if (ColasEstados::estadosEsperando()) {
            $this->continuar(self::FASE_ESTADOS, $this->despuesDe, self::ESPERA_CEDE);

            return;
        }
        $limiteFuentes = $this->origen + PlanificadorRecoleccion::HORAS_SEGUIMIENTO * 3600;
        $faltan = array_values(array_filter(ReconciliadorCaso::FUENTES, fn (string $f) => ! $this->respondio($caso, $f)));
        $portalCaido = in_array('portal', IncidenteFuente::fuentesCaidas(), true);
        if (($faltan !== [] || $portalCaido) && now()->getTimestamp() < $limiteFuentes) {
            $this->continuar(self::FASE_ESTADOS, $this->despuesDe, self::ESPERA_FUENTES_MIN * 60);

            return;
        }
        if ($faltan !== []) {
            Log::warning('Carga inicial: las fuentes no respondieron en el tope; se leen los estados con lo que hay.', ['caso_id' => $caso->id, 'faltan' => $faltan]);
        }

        DescargarEstadoDespacho::asegurarMemoria();
        $presupuesto = max(10, (int) config('fuentes.carga_inicial.presupuesto_s', 100));
        $r = $estados->procesar($caso, $portal, $this->despuesDe, max(1, (int) config('fuentes.carga_inicial.max_pdfs', 30)),
            now()->getTimestamp() + $presupuesto, fn (int $id) => Cache::put(self::PREFIJO_EN_CURSO.$this->corridaId, $id, now()->addHour()));
        Cache::forget(self::PREFIJO_EN_CURSO.$this->corridaId);
        Log::info('Carga inicial: estados del caso.', ['caso_id' => $caso->id, 'leidos' => $r['leidos'], 'descargas' => $r['descargas'], 'filas' => $r['filas'], 'pendientes' => $r['pendientes']]);

        if ($r['pendientes']) {
            $this->continuar(self::FASE_ESTADOS, $r['ultimo'], max(0, (int) config('fuentes.carga_inicial.espera_continuacion_s', 120)));

            return;
        }
        TurnoCargaInicial::terminar($this->casoId);
    }

    /** ¿La fuente respondió bien (ok o sin_cambios) para el caso desde el origen? */
    private function respondio(Caso $caso, string $fuente): bool
    {
        return Revision::where('caso_id', $caso->id)->where('fuente', $fuente)->whereIn('resultado', ['ok', 'sin_cambios'])
            ->where('inicio', '>=', Carbon::createFromTimestamp($this->origen))->exists();
    }

    /**
     * Continuación con el mismo origen, sin soltar el turno (latido adelantado hasta que corra);
     * pasado el tope de horas se abandona y el turno pasa al siguiente caso.
     */
    private function continuar(string $fase, int $despuesDe, int $retraso): void
    {
        $horas = max(1, (int) config('fuentes.carga_inicial.horas_maximas', 24));
        if (now()->addSeconds($retraso)->getTimestamp() > $this->origen + $horas * 3600) {
            Log::warning('Carga inicial: se alcanzó el tope de horas; quedan estados sin leer (los recientes los lee la corrida de estados).', ['caso_id' => $this->casoId]);
            TurnoCargaInicial::terminar($this->casoId);

            return;
        }
        $job = new self($this->casoId, $this->origen);
        $job->fase = $fase;
        $job->despuesDe = $despuesDe;
        TurnoCargaInicial::latido($this->casoId, $retraso, $fase, $despuesDe, $job->corridaId);
        if ($retraso > 0) {
            $job->delay(now()->addSeconds($retraso));
        }
        dispatch($job);
    }

    /**
     * Falla (excepción o timeout). La fase completa se repite en ESPERA_FALLA_MIN; la de estados
     * sigue después del estado que se estaba leyendo (si él es el problema, no frena a los demás).
     * Sin un estado en curso no hay qué saltar: se abandona y el turno pasa al siguiente.
     */
    public function failed(?Throwable $e = null): void
    {
        $enCurso = Cache::pull(self::PREFIJO_EN_CURSO.$this->corridaId);
        if ($this->fase === self::FASE_COMPLETA) {
            $this->continuar(self::FASE_COMPLETA, 0, self::ESPERA_FALLA_MIN * 60);

            return;
        }
        if (! is_int($enCurso)) {
            Log::warning('Carga inicial: falló la fase de estados fuera de un PDF; no se continúa.', ['caso_id' => $this->casoId]);
            TurnoCargaInicial::terminar($this->casoId);

            return;
        }
        $this->continuar(self::FASE_ESTADOS, max($enCurso, $this->despuesDe), self::ESPERA_FALLA_MIN * 60);
    }
}
