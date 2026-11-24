<?php

namespace App\Policies;

use App\Models\Seguimiento;
use App\Models\User;

class SeguimientoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->organizacion_id !== null
            && $user->rol !== null
            && ! $user->rol->esDePlataforma()
            && $user->rol->veContenidoDeCasos();
    }

    public function view(User $user, Seguimiento $seguimiento): bool
    {
        if (! $this->viewAny($user) || $user->organizacion_id !== $seguimiento->organizacion_id) {
            return false;
        }

        return $user->rol->veTodosLosCasosDeSuOrganizacion()
            || $seguimiento->asignados()->where('users.id', $user->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->organizacion_id !== null && (bool) $user->rol?->puedeModificarCasos();
    }

    public function asignar(User $user, Seguimiento $seguimiento): bool
    {
        return $user->organizacion_id === $seguimiento->organizacion_id
            && $user->rol === \App\Enums\Rol::AdminOrganizacion;
    }
}
