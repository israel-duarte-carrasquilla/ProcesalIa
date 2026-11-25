<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('procesalia:depurar-contactos')->daily();

// Recolector (Plan 2). La caché por defecto (database) admite locks, así que onOneServer es seguro.
// Sondas de disponibilidad de la Rama Judicial y avisos de caída/restablecimiento.
Schedule::command('procesalia:verificar-fuentes')->everyMinute()->withoutOverlapping(2)->onOneServer();
// Bandeja de salida: novedades que no se despacharon al confirmar.
Schedule::command('procesalia:despachar-novedades')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Recolección de todos los casos con seguimiento activo, todos los días; solo con RECOLECCION_ACTIVA.
Schedule::command('procesalia:recolectar')->cron((string) config('fuentes.recoleccion.cron', '0 * * * *'))
    ->when(fn () => (bool) config('fuentes.recoleccion.activa', false))
    ->withoutOverlapping(10)->onOneServer();
// Depuración diaria de revisiones y novedades despachadas, después del respaldo de las 08:30 UTC.
Schedule::command('procesalia:depurar-recoleccion')->dailyAt('09:15')->withoutOverlapping(60)->onOneServer();
