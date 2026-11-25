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
                // Falla interna (no de la fuente): se reporta y se cuenta aparte; no es éxito ni fallo.
                report($e);
                $monitor->registrarErrorInterno($fuente, $e);

                continue;
            }
            $texto = $error === null ? null : "{$error->tipo}: {$error->getMessage()}";
            $monitor->registrar($fuente, $texto, $error?->httpStatus);
            $this->line($fuente.': '.($texto ?? 'ok'));
        }
        $monitor->procesarAvisos();

        return self::SUCCESS;
    }
}
