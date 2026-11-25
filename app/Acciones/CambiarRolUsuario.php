<?php

namespace App\Acciones;

use App\Enums\Rol;
use App\Models\User;
use App\Support\Auditar;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Cambia el rol de un usuario de una organización (nunca a un rol de plataforma). */
class CambiarRolUsuario
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException rol nuevo no permitido
     * @throws DomainException último administrador activo
     */
    public function ejecutar(User $objetivo, User $por, Rol $nuevo): void
    {
        DB::transaction(function () use ($objetivo, $por, $nuevo) {
            $objetivo = User::whereKey($objetivo->getKey())->lockForUpdate()->firstOrFail();
            DesactivarUsuario::autorizar($objetivo, $por);

            if (($objetivo->rol?->esDePlataforma() ?? false) || $objetivo->organizacion_id === null) {
                throw new AuthorizationException('No tienes permiso para gestionar este usuario.');
            }

            if ($nuevo->esDePlataforma()) {
                throw ValidationException::withMessages(['rol' => 'Ese rol no se puede asignar dentro de una organización.']);
            }

            if ($objetivo->rol === $nuevo) {
                return;
            }

            if ($objetivo->rol === Rol::AdminOrganizacion && $objetivo->estaActivo()) {
                $otros = User::activos()
                    ->where('organizacion_id', $objetivo->organizacion_id)
                    ->where('rol', Rol::AdminOrganizacion->value)
                    ->whereNotNull('invitacion_aceptada_at')
                    ->whereKeyNot($objetivo->getKey())
                    ->lockForUpdate()
                    ->count();
                if ($otros === 0) {
                    throw new DomainException('No puedes quitar el rol al último administrador activo.');
                }
            }

            $antes = ['email' => $objetivo->email, 'rol' => $objetivo->rol?->value];
            $objetivo->rol = $nuevo;
            $objetivo->save();

            Auditar::registrar('usuario.rol_cambiado', $objetivo, $antes, [
                'email' => $objetivo->email,
                'rol' => $nuevo->value,
            ], User::find($por->getKey()));
        }, 3);
    }
}
