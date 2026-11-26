<?php

namespace App\Listeners;

use App\Acciones\ActivarOrganizacionRegistrada;
use App\Models\User;
use Illuminate\Auth\Events\Verified;

/** Al confirmar el correo, el administrador de una organización registrada puede activarla. */
class ActivarOrganizacionAlVerificarCorreo
{
    public function __construct(private readonly ActivarOrganizacionRegistrada $activar) {}

    public function handle(Verified $event): void
    {
        if ($event->user instanceof User) {
            $this->activar->intentar($event->user);
        }
    }
}
