<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Aislamiento multi-tenant: solo filas de la organización del usuario autenticado.
 * Sin usuario o con usuario de plataforma (organizacion_id null) => conjunto vacío.
 */
class OrganizacionScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $orgId = Auth::user()?->organizacion_id;

        if ($orgId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('organizacion_id'), $orgId);
    }
}
