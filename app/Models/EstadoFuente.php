<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstadoFuente extends Model
{
    protected $table = 'estado_fuentes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ultimo_ok_at' => 'datetime',
            'ultimo_fallo_at' => 'datetime',
        ];
    }

    public function incidenteAbierto(): BelongsTo
    {
        return $this->belongsTo(IncidenteFuente::class, 'incidente_abierto_id');
    }
}
