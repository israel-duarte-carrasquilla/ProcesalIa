<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\IncidenteFuente;
use App\Models\Seguimiento;
use Illuminate\Support\Facades\Cache;

/**
 * Reparte la recolección en lotes para la cola y recolecta cada caso con un lock propio.
 *
 * - Solo se recolectan casos con al menos un seguimiento activo hoy (Bogotá).
 * - Una fuente con incidente abierto se salta (se pasa a recolectar() solo lo sano).
 * - Lock por caso ("recolectar-caso:{id}", 600 s): si otra corrida lo tiene, el caso se salta
 *   sin error; así dos corridas simultáneas no duplican filas ni eventos.
 */
class PlanificadorRecoleccion
{
    public const LOCK_SEGUNDOS = 600;

    public function __construct(private readonly ReconciliadorCaso $reconciliador) {}

    /** @return list<int> ids de casos con seguimiento activo, en orden */
    public function casosConSeguimientoActivo(): array
    {
        $hoy = now(config('app.display_timezone'))->toDateString();

        return Seguimiento::sinAislamiento()
            ->whereDate('activo_desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('activo_hasta')->orWhereDate('activo_hasta', '>=', $hoy))
            ->distinct()
            ->orderBy('caso_id')
            ->pluck('caso_id')
            ->map(fn ($id) => (int) $id)
            ->all();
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
     * @param  list<int>  $casoIds
     * @param  list<string>  $fuentes
     * @return array{recolectados: int, saltados: int}
     */
    public function recolectarLote(array $casoIds, array $fuentes): array
    {
        $out = ['recolectados' => 0, 'saltados' => 0];
        $sanas = $this->fuentesSanas($fuentes);
        if ($sanas === []) {
            return $out;
        }
        foreach (Caso::whereIn('id', $casoIds)->orderBy('id')->get() as $caso) {
            $this->recolectarCaso($caso, $sanas) === null ? $out['saltados']++ : $out['recolectados']++;
        }

        return $out;
    }

    /**
     * Recolecta un caso con las fuentes dadas (ya filtradas). null si otra corrida tiene el lock.
     *
     * @param  list<string>  $fuentes
     */
    public function recolectarCaso(Caso $caso, array $fuentes): ?ResultadoRecoleccion
    {
        $lock = Cache::lock("recolectar-caso:{$caso->id}", self::LOCK_SEGUNDOS);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $this->reconciliador->recolectar($caso, app(ClienteCpnu::class), app(ClientePortal::class), $fuentes);
        } finally {
            $lock->release();
        }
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
