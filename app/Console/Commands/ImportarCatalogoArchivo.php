<?php

namespace App\Console\Commands;

use App\Importacion\ImportadorCatalogoArchivo;
use Illuminate\Console\Command;
use RuntimeException;

class ImportarCatalogoArchivo extends Command
{
    protected $signature = 'procesalia:importar-catalogo-archivo {ruta : CSV convertido del Excel del dueño}';

    protected $description = 'Completa el catálogo de despachos con departamento, municipio, distrito y circuito del archivo del dueño (CSV; solo imprime conteos)';

    public function handle(ImportadorCatalogoArchivo $importador): int
    {
        try {
            $r = $importador->importar((string) $this->argument('ruta'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line("Filas: {$r['filas']}; completados: {$r['completados']}; nuevos: {$r['nuevos']}; notarías omitidas: {$r['notarias']}; código inválido: {$r['invalidos']}; vacías: {$r['vacias']}.");

        return self::SUCCESS;
    }
}
