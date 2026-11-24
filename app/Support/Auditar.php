<?php

namespace App\Support;

use App\Models\Auditoria;
use App\Models\Organizacion;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class Auditar
{
    public static function registrar(string $accion, Model $entidad, ?array $antes, ?array $despues, ?Authenticatable $actor = null): void
    {
        $user = $actor ?? Auth::user();
        $request = app()->bound('request') && ! app()->runningInConsole() ? request() : null;

        Auditoria::create([
            'organizacion_id' => $entidad instanceof Organizacion
                ? $entidad->getKey()
                : ($entidad->getAttribute('organizacion_id') ?? $user?->organizacion_id),
            'user_id' => $user?->getAuthIdentifier(),
            'accion' => $accion,
            'entidad_tipo' => $entidad::class,
            'entidad_id' => $entidad->getKey(),
            'antes' => $antes,
            'despues' => $despues,
            'ip' => $request?->ip(),
        ]);
    }
}
