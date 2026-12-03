<?php

namespace App\Console\Commands;

use App\Recoleccion\RevisionTardias;
use Illuminate\Console\Command;

/** Lote nocturno de actuaciones registradas tarde (RevisionTardias). Solo imprime conteos. */
class RevisarTardias extends Command
{
    protected $signature = 'procesalia:revisar-tardias';

    protected $description = 'Encola la lectura de la página de actuaciones de CPNU de las instancias de turno (actuaciones registradas tarde)';

    public function handle(RevisionTardias $revision): int
    {
        $r = $revision->despachar();
        $this->line("Casos activos: {$r['casos']}; de turno hoy ({$r['turno']} de cada {$r['cada_dias']} días): {$r['de_turno']}; encolados: {$r['encolados']}");

        return self::SUCCESS;
    }
}
