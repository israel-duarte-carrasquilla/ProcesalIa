<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\User;

class UserPolicy
{
    /** Gestión de usuarios de la propia organización: solo su administrador. */
    public function viewAny(User $user): bool
    {
        return $user->rol === Rol::AdminOrganizacion && $user->organizacion_id !== null;
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, User $objetivo): bool
    {
        return $this->viewAny($user)
            && $user->organizacion_id === $objetivo->organizacion_id
            && ! ($objetivo->rol?->esDePlataforma() ?? false);
    }
}
