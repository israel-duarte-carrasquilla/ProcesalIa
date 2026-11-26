<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Juzgado en el portal: prefijo de los títulos de sus estados, por nombre de despacho de CPNU.
 * Dato público compartido (sin organizacion_id). origen: aprendido|manual (manual no se pisa).
 */
class DespachoPortal extends Model
{
    public const APRENDIDO = 'aprendido';

    public const MANUAL = 'manual';

    protected $table = 'despachos_portal';

    protected $fillable = [
        'despacho_nombre',
        'prefijo_portal',
        'origen',
        'ultimo_estado_fecha',
        'ultimo_intento_at',
        'sin_formato',
        'sin_formato_desde',
    ];

    protected function casts(): array
    {
        return [
            'ultimo_estado_fecha' => 'date',
            'ultimo_intento_at' => 'datetime',
            'sin_formato' => 'boolean',
            'sin_formato_desde' => 'datetime',
        ];
    }
}
