<?php

namespace App\Console\Commands;

use App\Recoleccion\TurnoCargaInicial;
use Illuminate\Console\Command;

/**
 * Plan 2c, Task 10: retoma el turno de la carga inicial si quedó libre (tras la pausa de 07:00-10:00,
 * un interruptor que se prendió o un trabajo que murió). El turno mira los interruptores.
 */
class CargaInicial extends Command
{
    protected $signature = 'procesalia:carga-inicial';

    protected $description = 'Encola la siguiente carga inicial pendiente si el turno está libre';

    public function handle(): int
    {
        $caso = TurnoCargaInicial::siguiente();
        $this->info('Cargas iniciales pendientes: '.TurnoCargaInicial::pendientes().($caso === null ? '.' : '; se encoló una.'));

        return self::SUCCESS;
    }
}
