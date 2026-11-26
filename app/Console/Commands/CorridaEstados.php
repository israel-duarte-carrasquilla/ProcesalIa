<?php

namespace App\Console\Commands;

use App\Recoleccion\CorridaEstados as Corrida;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Corrida de estados por juzgado (Plan 2c). Por defecto encola un trabajo por juzgado en la cola
 * 'estados' (su worker/cron es de las Tasks 4/5); --inline los corre aquí (uso manual). Sin
 * interruptor; la programación es de la Task 5. Solo imprime conteos (nunca radicados ni nombres).
 */
class CorridaEstados extends Command
{
    protected $signature = 'procesalia:corrida-estados
        {--fecha= : Día (AAAA-MM-DD) de Bogotá; por defecto, hoy en Bogotá}
        {--inline : Corre cada juzgado aquí mismo (uso manual): el resumen sale completo}';

    protected $description = 'Lee el estado del día de cada juzgado con casos seguidos (solo imprime conteos)';

    public function handle(Corrida $corrida): int
    {
        $zona = (string) config('app.display_timezone');
        $fecha = $this->option('fecha');
        if ($fecha !== null && (! is_string($fecha) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1
            || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4)))) {
            $this->error('Fecha inválida: use AAAA-MM-DD.');

            return self::INVALID;
        }
        $dia = $fecha === null ? now($zona)->startOfDay() : Carbon::createFromFormat('Y-m-d', $fecha, $zona)->startOfDay();
        $enCola = ! $this->option('inline');

        $r = $corrida->ejecutar($dia, enLinea: ! $enCola);

        $this->line("Corrida de estados del {$r->dia}".($enCola ? ' (encolada: los conteos de los juzgados llegan al terminar sus trabajos).' : '.'));
        $this->line("Juzgados consultados: {$r->juzgados}");
        $this->line("Estados encontrados: {$r->estadosEncontrados}; leídos: {$r->estadosLeidos}; incompletos: {$r->estadosIncompletos}");
        $this->line("Filas de radicados seguidos: {$r->filasSeguidas}");
        $this->line("Casos a la cola prioritaria: {$r->casosPrioritaria}");
        $this->line("Juzgados sin formato: {$r->sinFormato}");
        $this->line("Juzgados sin prefijo: {$r->sinPrefijo}");
        $this->line("Casos a revisión por radicado: {$r->porRadicado}");
        $this->line("Juzgados con prefijo sin resultados: {$r->prefijoSinResultados}");
        $this->line("Juzgados con falla: {$r->fallidos}");

        return self::SUCCESS;
    }
}
