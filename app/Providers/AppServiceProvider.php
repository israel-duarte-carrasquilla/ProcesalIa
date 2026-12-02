<?php

namespace App\Providers;

use App\Recoleccion\HorarioComunicaciones;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HorarioComunicaciones::class, fn () => new HorarioComunicaciones(
            (string) config('app.display_timezone', 'America/Bogota'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Contraseñas elegidas en la web (registro, cambio y recuperación).
        Password::defaults(fn () => Password::min(10)->letters()->numbers());

        VerifyEmail::toMailUsing(fn (object $notifiable, string $url) => (new MailMessage)
            ->subject('Confirma tu correo en ProcesalIA')
            ->greeting('Hola')
            ->line('Abre el enlace para confirmar tu correo.')
            ->action('Confirmar correo', $url)
            ->line('Si no creaste una cuenta en ProcesalIA, ignora este mensaje.')
            ->salutation('ProcesalIA'));
    }
}
