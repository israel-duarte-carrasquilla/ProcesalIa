<?php

namespace App\Console\Commands;

use App\Recoleccion\DirectorioDespachos;
use Illuminate\Console\Command;

class AprenderDespachos extends Command
{
    protected $signature = 'procesalia:aprender-despachos';

    protected $description = 'Aprende de las publicaciones guardadas el prefijo de cada juzgado en el portal (solo imprime conteos)';

    public function handle(DirectorioDespachos $directorio): int
    {
        $aprendidos = $directorio->aprender();
        $pendientes = $directorio->pendientes();
        $sinPrefijo = $pendientes->reject->tienePrefijo()->count();

        $this->line("Despachos con prefijo aprendido: {$aprendidos}.");
        $this->line("Despachos seguidos: {$pendientes->count()}; sin prefijo: {$sinPrefijo}.");

        return self::SUCCESS;
    }
}
