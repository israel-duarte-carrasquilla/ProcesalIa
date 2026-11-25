<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Dato público compartido entre organizaciones. */
class Actuacion extends Model
{
    protected $table = 'actuaciones';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fecha_actuacion' => 'date',
            'fecha_inicial' => 'date',
            'fecha_final' => 'date',
            'fecha_registro' => 'date',
            'fecha_fijacion' => 'date',
            'con_documentos' => 'boolean',
            'es_fijacion_estado' => 'boolean',
            'vista_primera_vez_at' => 'datetime',
            'actualizada_at' => 'datetime',
        ];
    }

    public function instancia(): BelongsTo
    {
        return $this->belongsTo(Instancia::class);
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(Documento::class);
    }

    public function publicaciones(): BelongsToMany
    {
        return $this->belongsToMany(Publicacion::class, 'actuacion_publicacion', 'actuacion_id', 'publicacion_id')
            ->withPivot('confianza')
            ->withTimestamps();
    }
}
