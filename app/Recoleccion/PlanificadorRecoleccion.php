<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\IncidenteFuente;
use App\Models\Seguimiento;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reparte la recolección en lotes para la cola y recolecta cada caso con un lock propio.
 *
 * - Solo se recolectan casos con al menos un seguimiento activo hoy (Bogotá).
 * - Una fuente con incidente abierto se salta (se pasa a recolectar() solo lo sano).
 * - Lock por caso ("recolectar-caso:{id}", 600 s): si otra corrida lo tiene, el caso se salta
 *   sin error; así dos corridas simultáneas no duplican filas ni eventos.
 * - Los lotes van a su propia cola (config fuentes.recoleccion.cola) para no frenar el correo.
 * - La corrida programada no encola si aún hay lotes de la anterior en la cola (atraso).
 * - La recolección completa tras un incidente tiene antirrebote de ANTIRREBOTE_SEGUNDOS por fuente.
 */
class PlanificadorRecoleccion
{
    public const LOCK_SEGUNDOS = 600;

    public const ANTIRREBOTE_SEGUNDOS = 1800;

    public function __construct(private readonly ReconciliadorCaso $reconciliador) {}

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
     * Corrida programada: no encola nada si quedan lotes pendientes (o en curso) de la anterior.
     *
     * @param  list<string>  $fuentes
     */
    public function despacharProgramada(array $fuentes = ReconciliadorCaso::FUENTES): int
    {
        $pendientes = $this->lotesPendientes();
        if ($pendientes > 0) {
            Log::warning('Recolección programada omitida: quedan lotes pendientes de la corrida anterior.', ['pendientes' => $pendientes]);

            return 0;
        }

        return $this->despacharLotes($fuentes);
    }

    /** Recolección completa de una fuente al cerrar su incidente; a lo sumo una cada 30 min. */
    public function despacharRecuperacion(string $fuente): int
    {
        if (! Cache::add("recoleccion-completa:{$fuente}", now()->getTimestamp(), self::ANTIRREBOTE_SEGUNDOS)) {
            Log::info("Recolección completa de {$fuente} omitida: ya se encoló una en los últimos 30 min.");

            return 0;
        }

        return $this->despacharLotes([$fuente]);
    }

    /** Trabajos en la cola de recolección (pendientes o en curso). Solo se mide con la cola database. */
    public function lotesPendientes(): int
    {
        $conexion = (string) config('queue.default');
        $cfg = (array) config("queue.connections.{$conexion}", []);
        if (($cfg['driver'] ?? null) !== 'database') {
            return 0;
        }

        return DB::connection($cfg['connection'] ?? null)
            ->table($cfg['table'] ?? 'jobs')
            ->where('queue', (string) config('fuentes.recoleccion.cola', 'recoleccion'))
            ->count();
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
        $sanas = $this->sinCpnuSiLimitada($this->fuentesSanas($fuentes));
        if ($sanas === []) {
            return $out;
        }
        // Si CPNU se limita a mitad del lote, el reconciliador no le pide nada más y deja a cada
        // caso restante una revisión 'limitado' ("omitido por límite de CPNU").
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
