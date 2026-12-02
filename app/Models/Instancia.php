<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Dato público compartido entre organizaciones (sin organizacion_id). */
class Instancia extends Model
{
    protected $guarded = [];

    /**
     * Regla del Plan 1: la identidad de una instancia es radicado completo + cod_despacho.
     * La columna sigue siendo nullable en la base de datos por ahora; la garantía vive aquí.
     */
    protected static function booted(): void
    {
        static::saving(function (Instancia $instancia) {
            if (trim((string) $instancia->cod_despacho) === '') {
                throw new \DomainException('Una instancia no puede guardarse sin cod_despacho (identidad = radicado + despacho).');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'solo_portal' => 'boolean',
            'es_privado' => 'boolean',
            'cod_despacho_provisional' => 'boolean',
            'fecha_proceso' => 'date',
            'ultima_actuacion_fecha' => 'date',
            'ultima_revision_at' => 'datetime',
            'detalle_revisado_at' => 'datetime',
            'refresco_completo_at' => 'datetime',
        ];
    }

    public function caso(): BelongsTo
    {
        return $this->belongsTo(Caso::class);
    }

    public function actuaciones(): HasMany
    {
        return $this->hasMany(Actuacion::class);
    }

    public function sujetos(): HasMany
    {
        return $this->hasMany(Sujeto::class);
    }

    /** Publicaciones asignadas a esta instancia (a través de caso_publicacion). */
    public function publicaciones(): BelongsToMany
    {
        return $this->belongsToMany(Publicacion::class, 'caso_publicacion', 'instancia_id', 'publicacion_id')
            ->withPivot('caso_id', 'asignacion')
            ->withTimestamps();
    }
}
