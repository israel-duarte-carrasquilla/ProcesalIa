<?php

namespace App\Acciones;

use App\Models\Organizacion;
use App\Models\User;
use App\Support\Auditar;
use Illuminate\Support\Facades\DB;

/** Alta de una organización ya activa por parte del superadministrador. */
class CrearOrganizacionActiva
{
    /**
     * @param  array<string, mixed>  $extraAuditoria
     */
    public function ejecutar(string $nombre, ?string $nit, User $super, array $extraAuditoria = []): Organizacion
    {
        return DB::transaction(function () use ($nombre, $nit, $super, $extraAuditoria) {
            $org = Organizacion::create([
                'nombre' => $nombre,
                'nit' => $nit,
                'origen' => 'superadmin',
            ]);
            $org->forceFill([
                'estado' => 'activa',
                'aprobada_por' => $super->id,
                'aprobada_at' => now(),
            ])->save();

            Auditar::registrar('organizacion.creada', $org, null, [
                'nombre' => $org->nombre,
                'origen' => 'superadmin',
                'estado' => 'activa',
            ] + $extraAuditoria, $super);

            return $org;
        });
    }
}
