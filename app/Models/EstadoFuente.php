<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstadoFuente extends Model
{
    protected $table = 'estado_fuentes';

    protected $fillable = [
        'fuente',
        'fallos_consecutivos',
        'exitos_consecutivos',
        'ultimo_ok_at',
        'ultimo_fallo_at',
        'ultimo_error',
        'incidente_abierto_id',
        'primer_fallo_at',
        'primer_exito_at',
    ];

    protected function casts(): array
    {
        return [
            'ultimo_ok_at' => 'datetime',
            'ultimo_fallo_at' => 'datetime',
            'primer_fallo_at' => 'datetime',
            'primer_exito_at' => 'datetime',
        ];
    }

    public function incidenteAbierto(): BelongsTo
    {
        return $this->belongsTo(IncidenteFuente::class, 'incidente_abierto_id');
    }
}
