<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class ProbarCorreo extends Command
{
    protected $signature = 'procesalia:probar-correo {email}';

    protected $description = 'Envía un correo de prueba para verificar la configuración de correo';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email']])->fails()) {
            $this->error('El correo indicado no es válido.');

            return self::FAILURE;
        }

        try {
            Mail::raw('Este es un correo de prueba de ProcesalIA. Si lo recibes, el correo está bien configurado.', function ($m) use ($email) {
                $m->to($email)->subject('Prueba de correo ProcesalIA');
            });
        } catch (Throwable $e) {
            $this->error('Error al enviar: '.$e::class.': '.Str::limit($e->getMessage(), 200, ''));

            return self::FAILURE;
        }

        $this->info("Correo enviado a {$email}");

        return self::SUCCESS;
    }
}
