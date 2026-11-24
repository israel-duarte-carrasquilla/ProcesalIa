<?php

namespace App\Console\Commands;

use App\Acciones\CrearOrganizacionActiva;
use App\Enums\Rol;
use App\Importacion\ImportadorCasos;
use App\Importacion\LectorListado;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ImportarListado extends Command
{
    protected $signature = 'procesalia:importar-listado {ruta : Listado markdown de chats} {--por= : Correo del superadministrador}';

    protected $description = 'Importa el listado de casos por chat: una organización activa por chat';

    public function handle(LectorListado $lector, ImportadorCasos $importador, CrearOrganizacionActiva $crear): int
    {
        $super = User::where('email', mb_strtolower((string) $this->option('por')))->first();
        if ($super === null || $super->rol !== Rol::Superadmin) {
            $this->error('--por debe ser el correo de un superadministrador existente.');

            return self::FAILURE;
        }

        try {
            $filas = $lector->desdeMarkdownDeChats((string) $this->argument('ruta'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $porGrupo = [];
        foreach ($filas as $fila) {
            $porGrupo[$fila['grupo']][] = $fila;
        }

        foreach ($porGrupo as $grupo => $filasGrupo) {
            $grupo = (string) $grupo;
            if ($grupo === '') {
                $this->warn('Se omiten '.count($filasGrupo).' filas sin nombre de chat.');

                continue;
            }

            $org = Organizacion::where('nombre', $grupo)->first()
                ?? $crear->ejecutar($grupo, null, $super, ['origen_importacion' => 'listado']);

            $r = $importador->importar($org, $super, $filasGrupo);
            $this->line(sprintf(
                '%s: importadas=%d repetidas=%d revisar=%d rechazadas=%d',
                $grupo, $r->importadas(), $r->repetidas(), $r->revisar(), $r->rechazadas(),
            ));
        }

        return self::SUCCESS;
    }
}
