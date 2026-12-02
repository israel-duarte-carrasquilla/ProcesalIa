<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Bitácora del recolector. */
class Revision extends Model
{
    protected $table = 'revisiones';

    protected $fillable = [
        'fuente',
        'caso_id',
        'inicio',
        'duracion_ms',
        'resultado',
        'error_tipo',
        'error_mensaje',
        'modo',
    ];

    protected function casts(): array
    {
        return ['inicio' => 'datetime'];
    }

    /** La columna es VARCHAR(500): se trunca para no fallar en MySQL estricto. */
    protected function errorMensaje(): Attribute
    {
        return Attribute::set(fn (?string $valor) => $valor === null ? null : Str::limit($valor, 500, ''));
    }

    public function caso(): BelongsTo
    {
        return $this->belongsTo(Caso::class);
    }
}
