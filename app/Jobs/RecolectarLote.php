<?php

namespace App\Jobs;

use App\Recoleccion\PlanificadorRecoleccion;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Recolecta un lote de casos. Producción usa la cola database (cron cada minuto con
 * --max-time=50): $timeout < retry_after (DB_QUEUE_RETRY_AFTER = 360) para que otro worker no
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
 */
class RecolectarLote implements ShouldQueue
{
    use Queueable;

    public const PREFIJO_PUESTO = 'recoleccion-worker-slot-';

    public const ESPERA_SIN_PUESTO = 60;

    public const HORAS_DE_ESPERA = 2;

    public int $timeout = 300;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /**
     * @param  list<int>  $casoIds
     * @param  list<string>  $fuentes
     */
    public function __construct(public array $casoIds, public array $fuentes)
    {
        // Cola propia: un lote largo no frena los correos (worker aparte, ver docs/runbook.md §8).
        $this->onQueue((string) config('fuentes.recoleccion.cola', 'recoleccion'));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::HORAS_DE_ESPERA);
    }

    public function handle(PlanificadorRecoleccion $planificador): void
    {
        $puesto = $this->tomarPuesto();
        if ($puesto === null) {
            $this->release(self::ESPERA_SIN_PUESTO);

            return;
        }
        try {
            $planificador->recolectarLote($this->casoIds, $this->fuentes);
        } finally {
            $puesto->release();
        }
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
