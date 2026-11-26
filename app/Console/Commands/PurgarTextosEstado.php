<?php

namespace App\Console\Commands;

use App\Models\Publicacion;
use Illuminate\Console\Command;

/** Plan 2c, Task 10: borra el texto guardado de los estados leídos hace más de ESTADO_TEXTO_DIAS días. */
class PurgarTextosEstado extends Command
{
    protected $signature = 'procesalia:purgar-textos-estado';

    protected $description = 'Borra el texto guardado de los estados leídos hace más de ESTADO_TEXTO_DIAS días (120)';

    public function handle(): int
    {
        $this->info('Textos de estados purgados: '.Publicacion::purgarTextosViejos().'.');

        return self::SUCCESS;
    }
}
