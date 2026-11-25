<?php

namespace App\Acciones;

use App\Enums\Rol;
use App\Models\User;
use App\Support\Auditar;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DesactivarUsuario
{
    public function ejecutar(User $objetivo, User $por): void
    {
        DB::transaction(function () use ($objetivo, $por) {
            // Primero se bloquea la fila del objetivo; todo se verifica contra la fila bloqueada.
            $objetivo = User::whereKey($objetivo->getKey())->lockForUpdate()->firstOrFail();
            self::autorizar($objetivo, $por);

            if ($objetivo->is($por)) {
                throw new DomainException('No puedes desactivarte a ti mismo.');
            }

            if (! $objetivo->estaActivo()) {
                return; // Ya estaba desactivado: sin cambios ni auditoría.
            }

            if ($objetivo->rol === Rol::AdminOrganizacion) {
                $otros = User::activos()
                    ->where('organizacion_id', $objetivo->organizacion_id)
                    ->where('rol', Rol::AdminOrganizacion->value)
                    ->whereNotNull('invitacion_aceptada_at')
                    ->whereKeyNot($objetivo->getKey())
                    ->lockForUpdate()
                    ->count();
                if ($otros === 0) {
                    throw new DomainException('No se puede desactivar al último administrador activo de la organización.');
                }
            }

            // Defensa en profundidad: con un actor superadmin activo distinto del objetivo siempre queda
            // otro superadmin activo, por lo que esta guarda no se alcanza por la vía normal.
            if ($objetivo->rol === Rol::Superadmin) {
                $otros = User::activos()
                    ->where('rol', Rol::Superadmin->value)
                    ->whereKeyNot($objetivo->getKey())
                    ->lockForUpdate()
                    ->count();
                if ($otros === 0) {
                    throw new DomainException('No se puede desactivar al último superadministrador activo.');
                }
            }

            $antes = ['email' => $objetivo->email, 'rol' => $objetivo->rol?->value, 'desactivado_at' => null];

            $objetivo->forceFill([
                'desactivado_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();

            if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
                DB::table(config('session.table', 'sessions'))->where('user_id', $objetivo->getKey())->delete();
            }

            Auditar::registrar('usuario.desactivado', $objetivo, $antes, [
                'email' => $objetivo->email,
                'rol' => $objetivo->rol?->value,
                'desactivado_at' => $objetivo->desactivado_at->toIso8601String(),
            ], $por);
        }, 3);
    }

    /** @throws AuthorizationException */
    public static function autorizar(User $objetivo, User $por): void
    {
        // El actor se relee: debe seguir activo y conservar su rol en este momento.
        $por = User::find($por->getKey());
        if ($por === null || ! $por->estaActivo()) {
            throw new AuthorizationException('Tu usuario no está activo.');
        }

        if ($por->rol === Rol::Superadmin) {
            return;
        }

        if (
            $por->rol === Rol::AdminOrganizacion
            && $por->organizacion_id !== null
            && $por->organizacion_id === $objetivo->organizacion_id
            && ! ($objetivo->rol?->esDePlataforma() ?? false)
        ) {
            return;
        }

        throw new AuthorizationException('No tienes permiso para gestionar este usuario.');
    }
}
