<?php

namespace Tests\Concerns;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\Seguimiento;
use App\Models\User;

trait CreaEscenarios
{
    protected function organizacionActiva(string $nombre = 'Bufete'): Organizacion
    {
        $org = Organizacion::create([
            'nombre' => $nombre,
            'origen' => 'superadmin',
        ]);
        $org->forceFill(['estado' => EstadoOrganizacion::Activa])->save();

        return $org->refresh();
    }

    protected function usuarioDe(Organizacion $org, Rol $rol): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => $org->id, 'rol' => $rol])->save();

        return $u->refresh();
    }

    protected function seguir(Organizacion $org, User $por, string $radicado, array $asignarA = []): Seguimiento
    {
        return app(SeguirCaso::class)->ejecutar($org, $por, Radicado::desdeTexto($radicado), $asignarA);
    }
}
