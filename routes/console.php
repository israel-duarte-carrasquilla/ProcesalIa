<?php

use App\Dominio\Calendario\CalendarioHabil;
use App\Recoleccion\FranjaProgramada;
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
// Plan 2c, todo solo con RECOLECCION_ACTIVA y en hora de Bogotá (docs/runbook.md §8.3). Cada evento se
// evalúa cada minuto y corre una vez dentro de su franja de 10 min (FranjaProgramada): un cron del
// hosting atrasado no pierde la corrida. La franja va como último filtro.
$activa = fn () => (bool) config('fuentes.recoleccion.activa', false);
$habil = fn () => (new CalendarioHabil)->esHabil(now());
// Corrida de estados por juzgado (encola un trabajo por juzgado en la cola 'estados'). Días hábiles:
// 07, 08, 09, 12, 14, 15, 16, 17 y 19; las de 08 y 09 cubren la garantía de las 08:00-09:50.
Schedule::command('procesalia:corrida-estados')->everyMinute()
    ->when($activa)->when($habil)
    ->when(fn () => FranjaProgramada::abrir('corrida-estados', [7, 8, 9, 12, 14, 15, 16, 17, 19]))
    ->onFailure(fn () => FranjaProgramada::liberar('corrida-estados'))
    ->withoutOverlapping(10)->onOneServer();
// Fines de semana y festivos: una corrida a las 09:00 (decisión del dueño 2026-11-26).
Schedule::command('procesalia:corrida-estados')->everyMinute()
    ->when($activa)->skip($habil)
    ->when(fn () => FranjaProgramada::abrir('corrida-estados-no-habil', [9]))
    ->onFailure(fn () => FranjaProgramada::liberar('corrida-estados-no-habil'))
    ->withoutOverlapping(10)->onOneServer();
// Verificación de las 09:50 (días hábiles): casos revisados entre las 08:00 y las 09:50.
Schedule::command('procesalia:verificar-barrido')->everyMinute()
    ->when($activa)->when($habil)
    ->when(fn () => FranjaProgramada::abrir('verificar-barrido', [9], 50))
    ->onFailure(fn () => FranjaProgramada::liberar('verificar-barrido'))
    ->withoutOverlapping(10)->onOneServer();
// Confirmación continua (reemplaza la recolección completa de cada hora): cada hora, los casos
// confirmados hace más tiempo. A la media hora: el respaldo por radicado de la corrida de estados
// de la hora en punto ya está en la cola antes que ella.
Schedule::command('procesalia:confirmar-casos')->everyMinute()
    ->when($activa)
    ->when(fn () => FranjaProgramada::abrir('confirmar-casos', range(0, 23), 30))
    ->onFailure(fn () => FranjaProgramada::liberar('confirmar-casos'))
    ->withoutOverlapping(10)->onOneServer();
// Actuaciones registradas tarde (RevisionTardias): cada noche desde la 01:00, las instancias de turno
// (una de cada 3 días) leen su página de actuaciones de CPNU. Canal libre de noche.
Schedule::command('procesalia:revisar-tardias')->everyMinute()
    ->when($activa)
    ->when(fn () => FranjaProgramada::abrir('revisar-tardias', [1]))
    ->onFailure(fn () => FranjaProgramada::liberar('revisar-tardias'))
    ->withoutOverlapping(10)->onOneServer();
// Catálogo de despachos (Plan 2c, Task 8): portada pública del portal, cada domingo a las 03:00.
Schedule::command('procesalia:importar-catalogo-portal')->everyMinute()
    ->when($activa)->when(fn () => now()->setTimezone(FranjaProgramada::ZONA)->isSunday())
    ->when(fn () => FranjaProgramada::abrir('importar-catalogo-portal', [3]))
    ->onFailure(fn () => FranjaProgramada::liberar('importar-catalogo-portal'))
    ->withoutOverlapping(10)->onOneServer();
// Directorio de juzgados, cada día antes de la corrida de las 07:00: aprende prefijos de los estados
// guardados (06:00) y después prueba los generados desde el catálogo (06:20, hasta las 06:50).
Schedule::command('procesalia:aprender-despachos')->everyMinute()
    ->when($activa)
    ->when(fn () => FranjaProgramada::abrir('aprender-despachos', [6]))
    ->onFailure(fn () => FranjaProgramada::liberar('aprender-despachos'))
    ->withoutOverlapping(10)->onOneServer();
Schedule::command('procesalia:generar-prefijos', ['--hasta='.config('fuentes.catalogo.generar_prefijos_hasta', '06:50')])->everyMinute()
    ->when($activa)
    ->when(fn () => FranjaProgramada::abrir('generar-prefijos', [6], 20))
    ->onFailure(fn () => FranjaProgramada::liberar('generar-prefijos'))
    ->withoutOverlapping(30)->onOneServer();
// Carga inicial (Plan 2c, Task 10): retoma el turno cada 5 min (el turno mira CARGA_INICIAL_ACTIVA,
// RECOLECCION_ACTIVA salvo registros manuales, y la pausa de 07:00-10:00 de Bogotá).
Schedule::command('procesalia:carga-inicial')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
// Texto guardado de los estados (Plan 2c, Task 10): cada día a las 04:00 de Bogotá se purga el de los estados
// sin ningún caso con seguimiento activo. Mantenimiento: no depende de RECOLECCION_ACTIVA.
Schedule::command('procesalia:purgar-textos-estado')->everyMinute()
    ->when(fn () => FranjaProgramada::abrir('purgar-textos-estado', [4]))
    ->onFailure(fn () => FranjaProgramada::liberar('purgar-textos-estado'))
    ->withoutOverlapping(10)->onOneServer();
// Resumen diario a los superadministradores (verificación, capacidad, fallidos): idempotente por día,
// sale dentro del horario de comunicaciones; solo con FUENTES_AVISOS_ACTIVOS (lo comprueba el comando).
Schedule::command('procesalia:resumen-diario')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
// Depuración diaria de revisiones y novedades despachadas, después del respaldo de las 08:30 UTC.
