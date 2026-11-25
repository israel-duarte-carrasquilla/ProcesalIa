<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolicitudContacto extends Model
{
    protected $table = 'solicitudes_contacto';

    protected $fillable = [
        'nombre', 'empresa', 'correo', 'telefono', 'casos_aproximados', 'mensaje', 'ip', 'correo_enviado',
    ];

    protected function casts(): array
    {
        return ['correo_enviado' => 'boolean', 'casos_aproximados' => 'integer'];
    }
}
