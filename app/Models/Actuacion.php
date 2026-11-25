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

    protected $fillable = [
        'instancia_id',
        'cpnu_id_reg_actuacion',
        'cons_actuacion',
        'fecha_actuacion',
        'nombre',
        'anotacion',
        'fecha_inicial',
        'fecha_final',
        'fecha_registro',
        'con_documentos',
        'es_fijacion_estado',
        'fecha_fijacion',
        'fecha_fijacion_origen',
        'fecha_fijacion_ambigua',
        'termino_inicio',
        'termino_fin',
        'numero_estado',
        'documentos_revisados_at',
        'documentos_intentos',
        'vista_primera_vez_at',
        'actualizada_at',
    ];

    protected function casts(): array
    {
        return [
            'fecha_actuacion' => 'date',
            'fecha_inicial' => 'date',
            'fecha_final' => 'date',
            'fecha_registro' => 'date',
            'fecha_fijacion' => 'date',
            'fecha_fijacion_ambigua' => 'boolean',
            'termino_inicio' => 'date',
            'termino_fin' => 'date',
            'con_documentos' => 'boolean',
            'es_fijacion_estado' => 'boolean',
            'vista_primera_vez_at' => 'datetime',
            'actualizada_at' => 'datetime',
            'documentos_revisados_at' => 'datetime',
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
