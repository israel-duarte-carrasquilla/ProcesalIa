<?php

namespace App\Providers;

use App\Recoleccion\HorarioComunicaciones;
use Illuminate\Support\ServiceProvider;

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
        //
    }
}
