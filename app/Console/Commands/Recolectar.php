<?php

namespace App\Console\Commands;

use App\Models\Caso;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Console\Command;

class Recolectar extends Command
{
    protected $signature = 'procesalia:recolectar {radicado? : 21 o 23 dígitos; sin él, encola lotes de todos los casos} {--fuente=ambas : cpnu|portal|ambas}';

    protected $description = 'Recolecta actuaciones y publicaciones de la Rama Judicial (un caso al momento, o todos por la cola)';

    public function handle(PlanificadorRecoleccion $planificador): int
    {
        $fuente = (string) $this->option('fuente');
        if (! in_array($fuente, ['cpnu', 'portal', 'ambas'], true)) {
            $this->error('--fuente debe ser cpnu, portal o ambas.');

            return self::FAILURE;
        }
        $fuentes = $fuente === 'ambas' ? ReconciliadorCaso::FUENTES : [$fuente];

        $radicado = $this->argument('radicado');
        if ($radicado === null) {
            $lotes = $planificador->despacharProgramada($fuentes);
            $this->info("Lotes encolados: {$lotes}.");

            return self::SUCCESS;
        }

        $digitos = preg_replace('/\D/', '', (string) $radicado);
        if (! in_array(strlen($digitos), [21, 23], true) || $digitos !== preg_replace('/[\s-]/', '', (string) $radicado)) {
            $this->error('El radicado debe tener 21 o 23 dígitos.');

            return self::FAILURE;
        }

        return $this->sincrono($planificador, substr($digitos, 0, 21), $fuentes);
    }

    /** @param  list<string>  $fuentes */
    private function sincrono(PlanificadorRecoleccion $planificador, string $base, array $fuentes): int
    {
        $casos = Caso::where('radicado_base', $base)->get();
        if ($casos->isEmpty()) {
            $this->error('No hay caso con ese radicado.');

            return self::FAILURE;
        }
        $sanas = $planificador->fuentesSanas($fuentes);
        foreach (array_diff($fuentes, $sanas) as $caida) {
            $this->warn("Se salta {$caida}: tiene un incidente abierto.");
        }
        $antes = $sanas;
        $sanas = $planificador->sinCpnuSiLimitada($sanas);
        if ($sanas !== $antes) {
            $this->warn('Se salta cpnu: enfriamiento por límite de CPNU (HTTP 403/429) en curso.');
        }
        if ($sanas === []) {
            return self::SUCCESS;
        }

        foreach ($casos as $caso) {
            $r = $planificador->recolectarCaso($caso, $sanas);
            if ($r === null) {
                $this->warn("Caso {$caso->radicado_base}: otra recolección está en curso; se salta.");

                continue;
            }
            $this->line("Caso {$caso->radicado_base}: instancias nuevas: {$r->nuevasInstancias}, actuaciones nuevas: {$r->nuevasActuaciones}, "
                ."publicaciones nuevas: {$r->nuevasPublicaciones}, documentos nuevos: {$r->nuevosDocumentos}.");
            foreach ($r->errores as $f => $errores) {
                foreach ($errores as $e) {
                    $this->warn("  Error {$f} ({$e['tipo']}): {$e['mensaje']}");
                }
            }
        }

        return self::SUCCESS;
    }
}
