<?php

namespace App\Acciones;

use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use App\Support\Auditar;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Invita a un usuario: él mismo define su contraseña por un enlace que vence en 7 días. */
class InvitarUsuario
{
    public const MENSAJE_CORREO_TOMADO = 'Ese correo ya está registrado en ProcesalIA.';

    /**
     * Crea el usuario invitado y envía el correo después del commit (también el de una transacción externa).
     *
     * @throws ValidationException correo repetido o rol no permitido para el destino
     * @throws AuthorizationException el actor no tiene permiso o no está activo
     */
    public function ejecutar(?Organizacion $org, User $por, string $nombre, string $email, Rol $rol): ResultadoInvitacion
    {
        $usuario = DB::transaction(fn () => $this->crear($org, $por, $nombre, $email, $rol), 3);

        $resultado = new ResultadoInvitacion($usuario);
        DB::afterCommit(fn () => $resultado->marcarEnvio($this->enviar($usuario)));

        return $resultado;
    }

    /**
     * Validaciones, alta y auditoría. Debe llamarse dentro de una transacción; no envía correo.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function crear(?Organizacion $org, User $por, string $nombre, string $email, Rol $rol): User
    {
        $email = mb_strtolower(trim($email));
        $nombre = trim($nombre);

        $por = self::actorActivo($por);
        self::autorizarAlta($org, $por, $rol);

        Validator::make(
            ['name' => $nombre, 'email' => $email],
            ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email:rfc', 'max:255']],
        )->validate();

        if (User::where('email', $email)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['email' => self::MENSAJE_CORREO_TOMADO]);
        }

        try {
            $usuario = new User(['name' => $nombre, 'email' => $email, 'password' => Hash::make(Str::random(64))]);
            $usuario->rol = $rol;
            $usuario->organizacion_id = $org?->getKey();
            $usuario->invitacion_aceptada_at = null;
            $usuario->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => self::MENSAJE_CORREO_TOMADO]);
        }

        Auditar::registrar('usuario.invitado', $usuario, null, [
            'email' => $usuario->email,
            'rol' => $rol->value,
            'organizacion_id' => $usuario->organizacion_id,
        ], $por);

        return $usuario;
    }

    /** Crea el token y envía el correo. Nunca lanza: ante un fallo lo reporta y devuelve false. */
    public function enviar(User $usuario): bool
    {
        try {
            $token = Password::broker('invitaciones')->createToken($usuario);
            $usuario->notify(new InvitacionUsuario($token, $usuario->organizacion?->nombre ?? 'ProcesalIA'));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Reenvía la invitación (el enlace anterior deja de valer). Devuelve false si el correo no pudo enviarse.
     *
     * @throws AuthorizationException
     * @throws ValidationException si el usuario ya definió su contraseña o está desactivado
     */
    public function reenviar(User $objetivo, User $por): bool
    {
        $objetivo = DB::transaction(function () use ($objetivo, $por) {
            $objetivo = User::whereKey($objetivo->getKey())->lockForUpdate()->firstOrFail();
            DesactivarUsuario::autorizar($objetivo, $por);

            if ($objetivo->invitacion_aceptada_at !== null) {
                throw ValidationException::withMessages(['usuario' => 'Este usuario ya definió su contraseña.']);
            }
            if (! $objetivo->estaActivo()) {
                throw ValidationException::withMessages(['usuario' => 'Este usuario está desactivado.']);
            }

            $reciente = DB::table(config('auth.passwords.invitaciones.table'))
                ->where('email', $objetivo->email)
                ->where('created_at', '>', now()->subSeconds(60))
                ->exists();
            if ($reciente) {
                throw ValidationException::withMessages(['usuario' => 'Espera un minuto antes de reenviar.']);
            }

            Auditar::registrar('usuario.invitacion_reenviada', $objetivo, null, [
                'email' => $objetivo->email,
            ], User::find($por->getKey()));

            return $objetivo;
        }, 3);

        return $this->enviar($objetivo);
    }

    /** @throws AuthorizationException */
    private static function actorActivo(User $por): User
    {
        $por = User::find($por->getKey());
        if ($por === null || ! $por->estaActivo()) {
            throw new AuthorizationException('Tu usuario no está activo.');
        }

        return $por;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private static function autorizarAlta(?Organizacion $org, User $por, Rol $rol): void
    {
        if ($rol->esDePlataforma()) {
            if ($por->rol !== Rol::Superadmin) {
                throw new AuthorizationException('No tienes permiso para invitar usuarios de plataforma.');
            }
            if ($org !== null) {
                throw ValidationException::withMessages(['rol' => 'Ese rol no se puede asignar dentro de una organización.']);
            }

            return;
        }

        $esAdminDeLaOrg = $por->rol === Rol::AdminOrganizacion
            && $org !== null
            && $por->organizacion_id === $org->getKey();

        if ($por->rol !== Rol::Superadmin && ! $esAdminDeLaOrg) {
            throw new AuthorizationException('No tienes permiso para invitar usuarios a esta organización.');
        }
        if ($org === null) {
            throw ValidationException::withMessages(['rol' => 'Ese rol requiere una organización.']);
        }
        if (! Organizacion::find($org->getKey())?->estaActiva()) {
            throw ValidationException::withMessages(['organizacion' => 'La organización no está activa.']);
        }
    }
}
