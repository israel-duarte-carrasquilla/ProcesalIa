<?php

namespace App\Console\Commands;

use App\Recoleccion\MonitorDisponibilidad;
use App\Recoleccion\SondaFuentes;
use Illuminate\Console\Command;
use Throwable;

class VerificarFuentes extends Command
{
    protected $signature = 'procesalia:verificar-fuentes';

    protected $description = 'Sonda de disponibilidad de CPNU y del portal (cada minuto): abre/cierra incidentes y envía avisos';

    public function handle(SondaFuentes $sonda, MonitorDisponibilidad $monitor): int
    {
        foreach (MonitorDisponibilidad::FUENTES as $fuente) {
            try {
                $error = $sonda->probar($fuente);
            } catch (Throwable $e) {
                // Falla interna (no de la fuente): se reporta y no cuenta ni como éxito ni como fallo.
                report($e);

                continue;
            }
            $monitor->registrar($fuente, $error);
            $this->line($fuente.': '.($error ?? 'ok'));
        }
        $monitor->procesarAvisos();

        return self::SUCCESS;
    }
}
