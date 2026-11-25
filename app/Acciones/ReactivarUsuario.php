<?php

namespace App\Acciones;

use App\Models\User;
use App\Support\Auditar;
use Illuminate\Support\Facades\DB;

class ReactivarUsuario
{
    public function ejecutar(User $objetivo, User $por): void
    {
        DB::transaction(function () use ($objetivo, $por) {
            $objetivo = User::whereKey($objetivo->getKey())->lockForUpdate()->firstOrFail();
            DesactivarUsuario::autorizar($objetivo, $por);

            if ($objetivo->estaActivo()) {
                return;
            }

            $antes = ['email' => $objetivo->email, 'rol' => $objetivo->rol?->value, 'desactivado_at' => $objetivo->desactivado_at->toIso8601String()];
            $objetivo->forceFill(['desactivado_at' => null])->save();

            Auditar::registrar('usuario.reactivado', $objetivo, $antes, [
                'email' => $objetivo->email,
                'rol' => $objetivo->rol?->value,
                'desactivado_at' => null,
            ], $por);
        }, 3);
    }
}
