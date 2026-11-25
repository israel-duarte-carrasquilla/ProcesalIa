<?php

namespace App\Console\Commands;

use App\Recoleccion\DespachadorNovedades;
use Illuminate\Console\Command;

class DespacharNovedades extends Command
{
    protected $signature = 'procesalia:despachar-novedades';

    protected $description = 'Despacha las novedades pendientes de la bandeja de salida (las que no salieron al confirmar)';

    public function handle(DespachadorNovedades $despachador): int
    {
        $n = $despachador->despacharPendientes(200);
        $this->info("Novedades despachadas: {$n}.");

        return self::SUCCESS;
    }
}
