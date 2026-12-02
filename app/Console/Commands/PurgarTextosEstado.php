<?php

namespace App\Console\Commands;

use App\Models\Publicacion;
use Illuminate\Console\Command;

/** Plan 2c (Task 10; retención del dueño en Task 11): borra el texto guardado de los estados sin ningún caso abierto (seguimiento activo). */
class PurgarTextosEstado extends Command
{
    protected $signature = 'procesalia:purgar-textos-estado';

    protected $description = 'Borra el texto guardado de los estados que no están ligados a ningún caso con seguimiento activo';

    public function handle(): int
    {
        $this->info('Textos de estados purgados: '.Publicacion::purgarTextosViejos().'.');

        return self::SUCCESS;
    }
}
