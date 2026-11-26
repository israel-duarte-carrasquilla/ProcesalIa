<?php

namespace App\Console\Commands;

use App\Recoleccion\ResumenDiario as Resumen;
use Illuminate\Console\Command;

/** Resumen diario del recolector a los superadministradores (solo con FUENTES_AVISOS_ACTIVOS, dentro del horario de comunicaciones). */
class ResumenDiario extends Command
{
    protected $signature = 'procesalia:resumen-diario';

    protected $description = 'Envía a los superadministradores el resumen diario del recolector que ya toque (verificación, capacidad, fallidos)';

    public function handle(Resumen $resumen): int
    {
        $this->line('Resúmenes enviados: '.$resumen->enviarPendientes().'.');

        return self::SUCCESS;
    }
}
