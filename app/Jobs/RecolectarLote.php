<?php

namespace App\Jobs;

use App\Recoleccion\CanalCpnu;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Recolecta un lote de casos. Producción usa la cola database (worker por cron cada 5 min con
 * --max-time=290): $timeout < retry_after (DB_QUEUE_RETRY_AFTER = 360) para que otro worker no
 * lo tome de nuevo mientras corre.
 *
 * Tope de concurrencia: cada lote toma uno de los puestos "recoleccion-worker-slot-{n}"
 * (n = 1..fuentes.recoleccion.max_workers). Si todos están ocupados, el lote vuelve a la cola
 * con release(60) sin correr; así los workers del cron no se apilan contra la Rama Judicial.
 *
 * Intentos: un release cuenta como intento, así que no se usa $tries. retryUntil (+2 h desde
 * el despacho) limita cuánto puede esperar un puesto, y maxExceptions = 1 conserva "una sola
 * ejecución fallida": la primera excepción (o el timeout, por failOnTimeout) lo marca fallido y
 * la próxima corrida programada lo repite.
 *
 * Canal de CPNU (Plan 2c, Task 4): todo lote que consulta CPNU toma además el lock compartido
 * `cpnu-canal` (CanalCpnu), en las dos colas: nunca hay dos lotes hablando con CPNU. La prioritaria
 * no usa los puestos de recolección (tiene su worker) y, si el canal está ocupado, vuelve en
 * ESPERA_PRIORITARIA s; un lote de recolección no empieza, y cede el canal entre casos (el resto
 * va en un lote nuevo), si hay un prioritario esperando.
 *
 * Seguimiento: si una fuente estaba bloqueada (incidente o enfriamiento de CPNU), el
 * planificador encola un lote de seguimiento con esos casos y solo esa fuente, disponible desde
 * $disponibleDesde. $origen es el despacho del lote original (tope de 6 h para los seguimientos).
 */
class RecolectarLote implements ShouldQueue
{
    use Queueable;

    public const PREFIJO_PUESTO = 'recoleccion-worker-slot-';

    /** Nombre en el payload de los seguimientos ("displayName"); así se cuentan aparte en `jobs`. */
    public const NOMBRE_SEGUIMIENTO = 'RecolectarLote:seguimiento:';

    public const ESPERA_SIN_PUESTO = 60;

    public const HORAS_DE_ESPERA = 2;

    /** Un lote prioritario que encuentra el canal de CPNU ocupado vuelve en estos segundos. */
    public const ESPERA_PRIORITARIA = 5;

    /** Un lote de recolección que cede el canal a la prioritaria (o su resto) vuelve en estos segundos. */
    public const ESPERA_CEDE = 30;

    /** Cola de los casos que aparecieron en un estado (Plan 2c); worker propio (docs/runbook.md §8). */
    public const COLA_PRIORITARIA = 'prioritaria';

    public const NOMBRE_PRIORITARIA = 'RecolectarLote:prioritaria';

    public int $timeout = 300;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /**
     * Timestamp del despacho del lote original. Con valor por defecto (y $disponibleDesde fuera
     * del constructor): un lote serializado antes de estas propiedades se deserializa sin ellas y
     * corre como lote normal, con origen = cuando corre.
     */
    public ?int $origen = null;

    /** Timestamp desde el que corre un lote de seguimiento; null en los lotes normales. */
    public ?int $disponibleDesde = null;

    /** Origen prioritaria: casos que aparecieron en un estado leído, en la cola 'prioritaria'. */
    public bool $prioritaria = false;

    /**
     * @param  list<int>  $casoIds
     * @param  list<string>  $fuentes
     * @param  ?int  $origen  timestamp del lote original (un seguimiento conserva el de su origen)
     * @param  ?int  $disponibleDesde  timestamp; solo en los lotes de seguimiento
     */
    public function __construct(public array $casoIds, public array $fuentes, ?int $origen = null, ?int $disponibleDesde = null)
    {
        $this->origen = $origen ?? now()->getTimestamp();
        $this->disponibleDesde = $disponibleDesde;
        // Cola propia: un lote largo no frena los correos (worker aparte, ver docs/runbook.md §8).
        $this->onQueue((string) config('fuentes.recoleccion.cola', 'recoleccion'));
    }

    /**
     * Lote de origen prioritaria (casos que aparecieron en un estado), con ambas fuentes, en la
     * cola 'prioritaria'.
     *
     * @param  list<int>  $casoIds
     */
    public static function prioritaria(array $casoIds): self
    {
        $lote = new self(array_values($casoIds), ReconciliadorCaso::FUENTES);
        $lote->prioritaria = true;
        $lote->onQueue(self::COLA_PRIORITARIA);

        return $lote;
    }

    public function esSeguimiento(): bool
    {
        return $this->disponibleDesde !== null;
    }

    public function displayName(): string
    {
        if ($this->prioritaria) {
            return self::NOMBRE_PRIORITARIA;
        }

        return $this->esSeguimiento() ? self::NOMBRE_SEGUIMIENTO.implode(',', $this->fuentes) : static::class;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::HORAS_DE_ESPERA);
    }

    public function handle(PlanificadorRecoleccion $planificador): void
    {
        // Un seguimiento que llega antes de tiempo (p. ej. con la cola sync) vuelve a esperar.
        $faltan = (int) $this->disponibleDesde - now()->getTimestamp();
        if ($this->esSeguimiento() && $faltan > 0) {
            $this->release($faltan);

            return;
        }
        $usaCpnu = in_array('cpnu', $this->fuentes, true);
        // La prioritaria va primero: un lote de recolección no empieza si hay uno esperando.
        if (! $this->prioritaria && $usaCpnu && CanalCpnu::prioritariaEsperando()) {
            $this->release(self::ESPERA_CEDE);

            return;
        }
        // La prioritaria tiene su propio worker: no usa los puestos de recolección, solo el canal.
        $puesto = $this->prioritaria ? null : $this->tomarPuesto();
        if (! $this->prioritaria && $puesto === null) {
            $this->release(self::ESPERA_SIN_PUESTO);

            return;
        }
        $canal = $usaCpnu ? CanalCpnu::tomar($this->timeout + 30) : null;
        if ($usaCpnu && $canal === null) {
            $puesto?->release();
            $this->release($this->prioritaria ? self::ESPERA_PRIORITARIA : self::ESPERA_SIN_PUESTO);

            return;
        }
        try {
            if ($this->esSeguimiento()) {
                // Libera sus claves antes de correr: si la fuente sigue bloqueada, se reencola.
                foreach ($this->fuentes as $fuente) {
                    foreach ($this->casoIds as $id) {
                        Cache::forget(PlanificadorRecoleccion::claveSeguimiento($fuente, $id, $this->prioritaria));
                    }
                }
            }
            $planificador->recolectarLote(
                $this->casoIds,
                $this->fuentes,
                Carbon::createFromTimestamp($this->origen ?? now()->getTimestamp()),
                $this->esSeguimiento(),
                $this->prioritaria,
                // Entre caso y caso, un lote de recolección cede el canal a la prioritaria.
                $this->prioritaria || ! $usaCpnu ? null : fn () => CanalCpnu::prioritariaEsperando(),
            );
        } finally {
            $canal?->release();
            $puesto?->release();
        }
    }

    /**
     * Lote con los casos que este no alcanzó a correr (cedió el canal o el caso estaba tomado):
     * mismas fuentes, origen y clase (prioritario o no), disponible en ESPERA_CEDE segundos.
     *
     * @param  list<int>  $casoIds
     */
    public static function resto(array $casoIds, array $fuentes, int $origen, bool $seguimiento, bool $prioritaria): self
    {
        $hasta = now()->addSeconds(self::ESPERA_CEDE);
        $lote = new self(array_values($casoIds), array_values($fuentes), $origen, $seguimiento ? $hasta->getTimestamp() : null);
        if ($prioritaria) {
            $lote->prioritaria = true;
            $lote->onQueue(self::COLA_PRIORITARIA);
        }
        $lote->delay($hasta);

        return $lote;
    }

    /** Primer puesto libre; el lock dura algo más que el timeout por si el worker muere sin soltarlo. */
    private function tomarPuesto(): ?Lock
    {
        $max = max(1, (int) config('fuentes.recoleccion.max_workers', 1));
        for ($n = 1; $n <= $max; $n++) {
            $lock = Cache::lock(self::PREFIJO_PUESTO.$n, $this->timeout + 30);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
