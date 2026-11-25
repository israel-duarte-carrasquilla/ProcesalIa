<?php

namespace App\Acciones;

use App\Models\User;

class ResultadoInvitacion
{
    public function __construct(public readonly User $usuario, private bool $correoEnviado = false) {}

    /** Si el envío se difiere hasta el commit de una transacción externa, refleja el estado al momento de leerlo. */
    public function marcarEnvio(bool $enviado): void
    {
        $this->correoEnviado = $enviado;
    }

    public function correoEnviado(): bool
    {
        return $this->correoEnviado;
    }
}
