<?php

namespace App\Jobs;

use App\Recoleccion\PlanificadorRecoleccion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Recolecta un lote de casos. Producción usa la cola database (cron cada minuto con
 * --max-time=50): $timeout < retry_after (DB_QUEUE_RETRY_AFTER = 360) para que otro worker no
 * lo tome de nuevo mientras corre, y un solo intento (la próxima pasada programada lo repite).
 */
class RecolectarLote implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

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

    public function handle(PlanificadorRecoleccion $planificador): void
    {
        $planificador->recolectarLote($this->casoIds, $this->fuentes);
    }
}
