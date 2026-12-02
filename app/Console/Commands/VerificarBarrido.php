<?php

namespace App\Console\Commands;

use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\EstadosDelDia;
use Illuminate\Console\Command;

/** Verificación de las 09:50 (días hábiles; ventana 08:00-09:50). Solo imprime conteos (nunca radicados ni juzgados). */
class VerificarBarrido extends Command
{
    protected $signature = 'procesalia:verificar-barrido';

    protected $description = 'Cuenta los casos revisados entre las 08:00 y la hora actual (Bogotá; se programa a las 09:50), por estado de su juzgado o por radicado; deja un critical si falta alguno';

    private const NOMBRES = [
        EstadosDelDia::LEIDO => 'estado leído',
        EstadosDelDia::SIN_ESTADO => 'sin estado',
        EstadosDelDia::PREFIJO_VIEJO => 'prefijo sin resultados',
        EstadosDelDia::SIN_FORMATO => 'sin formato',
        EstadosDelDia::FALLIDO => 'fallidos',
        BarridoMatutino::SIN_CONSULTAR => 'sin consultar',
        BarridoMatutino::SIN_PREFIJO => 'sin prefijo',
        BarridoMatutino::SIN_PREFIJO_POSIBLE => 'sin prefijo posible',
    ];

    public function handle(BarridoMatutino $barrido): int
    {
        $res = $barrido->verificar();
        $cubiertos = $res['cubiertos_por_estado'] + $res['cubiertos_por_radicado'];
        $this->line("Casos cubiertos entre las {$res['ventana_desde']} y las {$res['ventana_hasta']}: {$cubiertos} de {$res['casos']} (por estado: {$res['cubiertos_por_estado']}; por radicado: {$res['cubiertos_por_radicado']})");
        $this->line('Juzgados: '.implode(', ', array_map(fn (string $k) => self::NOMBRES[$k].' '.($res['juzgados'][$k] ?? 0), array_keys(self::NOMBRES))));
        $res['a_tiempo'] ? $this->info('Todos los casos revisados.') : $this->warn("Casos sin revisar en la ventana: {$res['sin_revisar']}.");

        return self::SUCCESS;
    }
}
