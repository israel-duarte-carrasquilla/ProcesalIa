<?php

namespace App\Console\Commands;

use App\Recoleccion\BarridoMatutino as Barrido;
use Illuminate\Console\Command;

class BarridoMatutino extends Command
{
    protected $signature = 'procesalia:barrido-matutino';

    protected $description = 'Encola la recolección de todos los casos con seguimiento activo (08:00 Bogotá), primero los menos recientes';

    public function handle(Barrido $barrido): int
    {
        $this->info('Lotes del barrido encolados: '.$barrido->despachar().'.');

        return self::SUCCESS;
    }
}
