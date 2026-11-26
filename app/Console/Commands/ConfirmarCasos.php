<?php

namespace App\Console\Commands;

use App\Recoleccion\ConfirmacionContinua;
use Illuminate\Console\Command;

/** Confirmación continua (Plan 2c, Task 5): el lote de esta hora. Solo imprime conteos. */
class ConfirmarCasos extends Command
{
    protected $signature = 'procesalia:confirmar-casos';

    protected $description = 'Encola la confirmación de esta hora (CPNU y portal) de los casos confirmados hace más tiempo';

    public function handle(ConfirmacionContinua $confirmacion): int
    {
        $r = $confirmacion->despachar();
        $this->line('Día '.($r['habil'] ? 'hábil' : 'no hábil (verificación 1 a 1)').": casos / {$r['horas']} por hora.");
        $this->line("Casos activos: {$r['casos']}");
        $this->line("Necesarios por hora: {$r['necesarios']}; capacidad por hora: {$r['capacidad']} ({$r['segundos_por_caso']} s por caso)");
        $this->line("Casos encolados: {$r['encolados']}");
        if ($r['deficit'] > 0) {
            $this->warn("Faltan {$r['deficit']} casos por hora de capacidad: no todos se confirmarán hoy.");
        }

        return self::SUCCESS;
    }
}
