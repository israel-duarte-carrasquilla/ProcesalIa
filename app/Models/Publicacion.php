<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Publicación del portal (solo metadatos y enlaces; hechos globales). Dato público compartido.
 * Identidad: portal_file_entry_id (documento PDF) o portal_asset_entry_id (artículo de contenido
 * web, sin PDF: se enlaza url_vista); exactamente una.
 */
class Publicacion extends Model
{
    protected $table = 'publicaciones';

    protected $fillable = [
        'portal_file_entry_id',
        'portal_asset_entry_id',
        'titulo',
        'tipo',
        'numero_estado',
        'fecha_fijacion',
        'subida_at',
        'subida_por',
        'url_vista',
        'url_pdf',
        'url_pdf_intentos',
        'url_pdf_intentado_at',
        'extracto',
        'vista_primera_vez_at',
        'estado_incompleto',
        'estado_leido_at',
        'lectura_fallida_at',
    ];

    protected function casts(): array
    {
        return [
            'fecha_fijacion' => 'date',
            'subida_at' => 'datetime',
            'vista_primera_vez_at' => 'datetime',
            'url_pdf_intentado_at' => 'datetime',
            'estado_incompleto' => 'boolean',
            'estado_leido_at' => 'datetime',
            'lectura_fallida_at' => 'datetime',
        ];
    }

    /** Casos en los que aparece (un estado lista varios), con su instancia y asignación por caso. */
    public function casos(): BelongsToMany
    {
        return $this->belongsToMany(Caso::class, 'caso_publicacion', 'publicacion_id', 'caso_id')
            ->withPivot('instancia_id', 'asignacion')
            ->withTimestamps();
    }

    public function actuaciones(): BelongsToMany
    {
        return $this->belongsToMany(Actuacion::class, 'actuacion_publicacion', 'publicacion_id', 'actuacion_id')
            ->withPivot('confianza')
            ->withTimestamps();
    }
}
