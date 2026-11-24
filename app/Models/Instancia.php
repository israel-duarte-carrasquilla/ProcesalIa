<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dato público compartido entre organizaciones (sin organizacion_id). */
class Instancia extends Model
{
    protected $guarded = [];

    public function caso(): BelongsTo
    {
        return $this->belongsTo(Caso::class);
    }
}
