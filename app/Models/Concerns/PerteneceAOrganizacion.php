<?php

namespace App\Models\Concerns;

use App\Models\Organizacion;
use App\Models\Scopes\OrganizacionScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait PerteneceAOrganizacion
{
    public static function bootPerteneceAOrganizacion(): void
    {
        static::addGlobalScope(new OrganizacionScope);
    }

    /**
     * Consulta sin aislamiento. Solo para consola, jobs y pruebas; nunca en controladores web.
     */
    public static function sinAislamiento(): Builder
    {
        return static::withoutGlobalScope(OrganizacionScope::class);
    }

    public function organizacion(): BelongsTo
    {
        return $this->belongsTo(Organizacion::class);
    }
}
