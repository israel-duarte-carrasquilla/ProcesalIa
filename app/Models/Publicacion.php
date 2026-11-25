<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** PDF del portal (solo metadatos y enlaces). Dato público compartido. */
class Publicacion extends Model
{
    protected $table = 'publicaciones';

    protected $fillable = [
        'caso_id',
        'instancia_id',
        'portal_file_entry_id',
        'titulo',
        'tipo',
        'numero_estado',
        'fecha_fijacion',
        'subida_at',
        'subida_por',
        'url_vista',
        'url_pdf',
        'extracto',
        'asignacion',
        'vista_primera_vez_at',
    ];

    protected function casts(): array
    {
        return [
            'fecha_fijacion' => 'date',
            'subida_at' => 'datetime',
            'vista_primera_vez_at' => 'datetime',
        ];
    }

    public function caso(): BelongsTo
    {
        return $this->belongsTo(Caso::class);
    }

    public function instancia(): BelongsTo
    {
        return $this->belongsTo(Instancia::class);
    }

    public function actuaciones(): BelongsToMany
    {
        return $this->belongsToMany(Actuacion::class, 'actuacion_publicacion', 'publicacion_id', 'actuacion_id')
            ->withPivot('confianza')
            ->withTimestamps();
    }
}
