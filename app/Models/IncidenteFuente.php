<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IncidenteFuente extends Model
{
    protected $table = 'incidentes_fuente';

    protected $guarded = [];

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
