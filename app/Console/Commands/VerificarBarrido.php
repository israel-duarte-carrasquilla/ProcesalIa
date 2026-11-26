<?php

namespace App\Console\Commands;

use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\EstadosDelDia;
use Illuminate\Console\Command;

/** Verificación de las 09:00 (días hábiles). Solo imprime conteos (nunca radicados ni juzgados). */
class VerificarBarrido extends Command
{
    protected $signature = 'procesalia:verificar-barrido';

    protected $description = 'Cuenta los casos revisados desde las 07:00 (Bogotá), por estado de su juzgado o por radicado; deja un critical si falta alguno';

    private const NOMBRES = [
        EstadosDelDia::LEIDO => 'estado leído',
        EstadosDelDia::SIN_ESTADO => 'sin estado',
        EstadosDelDia::PREFIJO_VIEJO => 'prefijo sin resultados',
        EstadosDelDia::SIN_FORMATO => 'sin formato',
        EstadosDelDia::FALLIDO => 'fallidos',
        BarridoMatutino::SIN_CONSULTAR => 'sin consultar',
        BarridoMatutino::SIN_PREFIJO => 'sin prefijo',
    ];

    public function handle(BarridoMatutino $barrido): int
    {
        $res = $barrido->verificar();
        $cubiertos = $res['cubiertos_por_estado'] + $res['cubiertos_por_radicado'];
        $this->line("Casos cubiertos: {$cubiertos} de {$res['casos']} (por estado: {$res['cubiertos_por_estado']}; por radicado: {$res['cubiertos_por_radicado']})");
        $this->line('Juzgados: '.implode(', ', array_map(fn (string $k) => self::NOMBRES[$k].' '.$res['juzgados'][$k], array_keys(self::NOMBRES))));
        $res['a_tiempo'] ? $this->info('Todos los casos revisados.') : $this->warn("Casos sin revisar desde las 07:00: {$res['sin_revisar']}.");

        return self::SUCCESS;
    }
}
