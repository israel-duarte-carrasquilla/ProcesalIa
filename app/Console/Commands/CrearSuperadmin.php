<?php

namespace App\Console\Commands;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CrearSuperadmin extends Command
{
    protected $signature = 'procesalia:crear-superadmin {email}';

    protected $description = 'Crea un usuario superadministrador de la plataforma';

    public function handle(): int
    {
        $email = mb_strtolower($this->argument('email'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('El correo no es válido.');

            return self::FAILURE;
        }

        if (User::where('email', $email)->exists()) {
            $this->error('Ya existe un usuario con ese correo.');

            return self::FAILURE;
        }

        $nombre = trim((string) $this->ask('Nombre'));
        $clave = (string) $this->secret('Contraseña');
        $confirmacion = (string) $this->secret('Confirmar contraseña');

        if ($nombre === '') {
            $this->error('El nombre es obligatorio.');

            return self::FAILURE;
        }
        if (mb_strlen($clave) < 12) {
            $this->error('La contraseña debe tener al menos 12 caracteres.');

            return self::FAILURE;
        }
        if ($clave !== $confirmacion) {
            $this->error('La confirmación de la contraseña no coincide.');

            return self::FAILURE;
        }

        $user = new User(['name' => $nombre, 'email' => $email, 'password' => Hash::make($clave)]);
        $user->rol = Rol::Superadmin;
        $user->organizacion_id = null;
        $user->email_verified_at = now();
        $user->invitacion_aceptada_at = now();
        $user->save();

        $this->info("Superadministrador {$email} creado.");

        return self::SUCCESS;
    }
}
