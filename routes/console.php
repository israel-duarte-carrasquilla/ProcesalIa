<?php

use App\Recoleccion\BarridoMatutino;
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
// No corre en la hora del barrido matutino (08:00-08:59 Bogotá), para no solaparse con él.
Schedule::command('procesalia:recolectar')->cron((string) config('fuentes.recoleccion.cron', '0 * * * *'))
    ->when(fn () => (bool) config('fuentes.recoleccion.activa', false))
    ->skip(fn () => BarridoMatutino::enHoraDelBarrido())
    ->withoutOverlapping(10)->onOneServer();
// Barrido matutino (requisito del dueño): todos los casos entre las 08:00 y las 09:00 de Bogotá,
// y a las 09:00 la verificación (critical en el log si falta alguno). Solo con RECOLECCION_ACTIVA.
Schedule::command('procesalia:barrido-matutino')->dailyAt('08:00')->timezone(BarridoMatutino::ZONA)
    ->when(fn () => (bool) config('fuentes.recoleccion.activa', false))
    ->withoutOverlapping(10)->onOneServer();
Schedule::command('procesalia:verificar-barrido')->dailyAt('09:00')->timezone(BarridoMatutino::ZONA)
    ->when(fn () => (bool) config('fuentes.recoleccion.activa', false))
    ->withoutOverlapping(10)->onOneServer();
// Depuración diaria de revisiones y novedades despachadas, después del respaldo de las 08:30 UTC.
