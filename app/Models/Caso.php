<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Dato público compartido entre organizaciones (sin organizacion_id). */
class Caso extends Model
{
    protected $fillable = ['radicado_base'];

    protected function casts(): array
    {
        return [
            'solo_portal' => 'boolean',
            'fijacion_recalculada_at' => 'datetime',
        ];
    }

    public function instancias(): HasMany
    {
        return $this->hasMany(Instancia::class);
    }

    public function publicaciones(): BelongsToMany
    {
        return $this->belongsToMany(Publicacion::class, 'caso_publicacion', 'caso_id', 'publicacion_id')
            ->withPivot('instancia_id', 'asignacion')
            ->withTimestamps();
    }

    public function revisiones(): HasMany
    {
        return $this->hasMany(Revision::class);
    }
}
