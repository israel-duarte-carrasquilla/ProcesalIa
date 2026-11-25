<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IncidenteFuente extends Model
{
    protected $table = 'incidentes_fuente';

    protected $fillable = [
        'fuente',
        'inicio_at',
        'fin_at',
        'duracion_segundos',
        'ultimo_error',
        'aviso_caida_enviado_at',
        'aviso_restablecimiento_enviado_at',
        'usuarios_avisados',
    ];

    protected function casts(): array
    {
        return [
            'inicio_at' => 'datetime',
            'fin_at' => 'datetime',
            'aviso_caida_enviado_at' => 'datetime',
            'aviso_restablecimiento_enviado_at' => 'datetime',
        ];
    }

    public function estaAbierto(): bool
    {
        return $this->fin_at === null;
    }
}
