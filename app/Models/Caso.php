<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Dato público compartido entre organizaciones (sin organizacion_id). */
class Caso extends Model
{
    protected $fillable = ['radicado_base'];

    public function instancias(): HasMany
    {
        return $this->hasMany(Instancia::class);
    }

    public function publicaciones(): HasMany
    {
        return $this->hasMany(Publicacion::class);
    }

    public function revisiones(): HasMany
    {
        return $this->hasMany(Revision::class);
    }
}
