<?php

namespace App\Console\Commands;

use App\Models\SolicitudContacto;
use Illuminate\Console\Command;

class DepurarContactos extends Command
{
    protected $signature = 'procesalia:depurar-contactos';

    protected $description = 'Borra la IP de solicitudes de contacto con más de 6 meses y elimina las de más de 24 meses';

    public function handle(): int
    {
        $ips = SolicitudContacto::whereNotNull('ip')->where('created_at', '<', now()->subMonths(6))->update(['ip' => null]);
        $borradas = SolicitudContacto::where('created_at', '<', now()->subMonths(24))->delete();

        $this->info("IP borradas: {$ips}. Solicitudes eliminadas: {$borradas}.");

        return self::SUCCESS;
    }
}
