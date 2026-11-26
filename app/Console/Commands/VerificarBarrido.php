<?php

namespace App\Console\Commands;

use App\Recoleccion\BarridoMatutino;
use Illuminate\Console\Command;

class VerificarBarrido extends Command
{
    protected $signature = 'procesalia:verificar-barrido';

    protected $description = 'Cuenta, por fuente, los casos sin consulta correcta desde las 08:00 (Bogotá); deja un critical si falta alguno';

    public function handle(BarridoMatutino $barrido): int
    {
        $res = $barrido->verificar();
        foreach ($res['consultados'] as $fuente => $n) {
            $this->line("{$fuente}: {$n} de {$res['casos']} casos consultados.");
        }
        $res['a_tiempo'] ? $this->info('Barrido completo.') : $this->warn('Barrido incompleto.');
        if ($res['excede_capacidad']) {
            $this->warn("Los casos no caben en una hora: capacidad estimada {$res['capacidad']} casos.");
        }

        return self::SUCCESS;
    }
}
