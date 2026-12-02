<?php

namespace App\Console\Commands;

use App\Fuentes\Portal\ClientePortal;
use App\Recoleccion\DirectorioDespachos;
use Illuminate\Console\Command;

class GenerarPrefijos extends Command
{
    protected $signature = 'procesalia:generar-prefijos {--limite= : juzgados por corrida (por defecto fuentes.catalogo.generar_prefijos_limite)}
        {--hasta= : hora límite HH:MM de Bogotá (la programada usa fuentes.catalogo.generar_prefijos_hasta)}
        {--max-busquedas= : tope de búsquedas (por defecto fuentes.catalogo.generar_prefijos_max_busquedas)}';

    protected $description = 'Prueba en el portal los prefijos generados desde el catálogo para los juzgados seguidos sin prefijo (solo imprime conteos)';

    public function handle(DirectorioDespachos $directorio, ClientePortal $portal): int
    {
        $limite = $this->option('limite');
        $limite = $limite === null ? (int) config('fuentes.catalogo.generar_prefijos_limite', 30) : (int) $limite;
        $hasta = null;
        if (is_string($this->option('hasta')) && preg_match('/^(\d{1,2}):(\d{2})$/', $this->option('hasta'), $m) === 1) {
            $hasta = now((string) config('app.display_timezone'))->setTime((int) $m[1], (int) $m[2]);
        }
        $max = $this->option('max-busquedas');
        $r = $directorio->generarPrefijos($portal, $limite, $hasta, $max === null ? null : (int) $max);
        if ($r['pausa']) {
            $this->line('El portal está en incidente: no se generó nada.');

            return self::SUCCESS;
        }
        $this->line("Juzgados intentados: {$r['juzgados']}; prefijos generados: {$r['generados']}; sin prefijo posible: {$r['sin_prefijo_posible']}; sin candidatos: {$r['sin_candidatos']}; candidatos ambiguos descartados: {$r['ambiguos']}; búsquedas: {$r['busquedas']}.");
        if ($r['presupuesto']) {
            $this->line('Se alcanzó la hora límite o el tope de búsquedas: el resto queda para la próxima corrida.');
        }
        if ($r['error']) {
            $this->error('La búsqueda del portal falló en algún juzgado: quedó como intento fallido (con varias fallas seguidas, la corrida se detuvo).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
