<?php

use App\Dominio\Calendario\CalendarioHabil;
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
// Plan 2c (Task 5), todo solo con RECOLECCION_ACTIVA y en hora de Bogotá (docs/runbook.md §8.3).
$activa = fn () => (bool) config('fuentes.recoleccion.activa', false);
$habil = fn () => (new CalendarioHabil)->esHabil(now());
// Corrida de estados por juzgado (encola un trabajo por juzgado en la cola 'estados'). Días hábiles:
// 07, 08, 09, 12, 14, 15, 16, 17 y 19; las de 07-09 cubren la garantía de las 08:00-09:00.
Schedule::command('procesalia:corrida-estados')->cron('0 7,8,9,12,14,15,16,17,19 * * *')->timezone(BarridoMatutino::ZONA)
    ->when($activa)->when($habil)
    ->withoutOverlapping(10)->onOneServer();
// Fines de semana y festivos: una corrida a las 09:00 (decisión del dueño 2026-11-26).
Schedule::command('procesalia:corrida-estados')->dailyAt('09:00')->timezone(BarridoMatutino::ZONA)
    ->when($activa)->skip($habil)
    ->withoutOverlapping(10)->onOneServer();
// Verificación de las 09:00 (días hábiles): casos revisados desde las 07:00 por estado o por radicado.
Schedule::command('procesalia:verificar-barrido')->dailyAt('09:00')->timezone(BarridoMatutino::ZONA)
    ->when($activa)->when($habil)
    ->withoutOverlapping(10)->onOneServer();
// Confirmación continua (reemplaza la recolección completa de cada hora): cada hora, los casos
// confirmados hace más tiempo; hábil casos/24, fin de semana o festivo casos/20 (verificación 1 a 1).
// A la media hora, para no coincidir con las corridas de estados.
Schedule::command('procesalia:confirmar-casos')->hourlyAt(30)
    ->when($activa)
    ->withoutOverlapping(10)->onOneServer();
// Depuración diaria de revisiones y novedades despachadas, después del respaldo de las 08:30 UTC.
