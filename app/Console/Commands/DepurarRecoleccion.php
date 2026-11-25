<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Depuración diaria de las tablas del recolector que crecen sin fin:
 * - revisiones con inicio anterior a fuentes.retencion.revisiones_dias (30 por defecto);
 * - novedades_pendientes despachadas hace más de NOVEDADES_DIAS días.
 * Nunca borra novedades pendientes ni agotadas (despachada_at null): son las que hay que mirar.
 * Borra por tandas (por id ascendente) para no tener un DELETE largo bloqueando la tabla.
 */
class DepurarRecoleccion extends Command
{
    public const NOVEDADES_DIAS = 30;

    protected $signature = 'procesalia:depurar-recoleccion {--tanda=1000 : filas por DELETE}';

    protected $description = 'Borra revisiones viejas del recolector y novedades ya despachadas hace más de 30 días';

    public function handle(): int
    {
        $tanda = max(1, (int) $this->option('tanda'));
        $dias = max(1, (int) config('fuentes.retencion.revisiones_dias', 30));

        $revisiones = $this->porTandas('revisiones', fn ($q) => $q->where('inicio', '<', now()->subDays($dias)), $tanda);
        $novedades = $this->porTandas('novedades_pendientes', fn ($q) => $q->whereNotNull('despachada_at')
            ->where('despachada_at', '<', now()->subDays(self::NOVEDADES_DIAS)), $tanda);

        $this->info("Revisiones borradas: {$revisiones}. Novedades borradas: {$novedades}.");

        return self::SUCCESS;
    }

    private function porTandas(string $tabla, callable $filtro, int $tanda): int
    {
        $total = 0;
        do {
            $ids = $filtro(DB::table($tabla))->orderBy('id')->limit($tanda)->pluck('id')->all();
            if ($ids !== []) {
                $total += DB::table($tabla)->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === $tanda);

        return $total;
    }
}
