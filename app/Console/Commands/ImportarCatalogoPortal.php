<?php

namespace App\Console\Commands;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Recoleccion\ImportadorCatalogoPortal;
use Illuminate\Console\Command;

class ImportarCatalogoPortal extends Command
{
    protected $signature = 'procesalia:importar-catalogo-portal';

    protected $description = 'Importa el catálogo de despachos de la portada pública del portal (solo imprime conteos)';

    public function handle(ImportadorCatalogoPortal $importador): int
    {
        try {
            $r = $importador->importar();
        } catch (ErrorFuente $e) {
            $this->error('No se importó el catálogo: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line("Despachos en la portada: {$r['total']}; nuevos: {$r['nuevos']}; actualizados: {$r['actualizados']}; inactivos: {$r['inactivos']}.");
        if ($r['descartados'] > 0) {
            $this->line("Opciones descartadas (código inválido o sin nombre): {$r['descartados']}.");
        }

        return self::SUCCESS;
    }
}
