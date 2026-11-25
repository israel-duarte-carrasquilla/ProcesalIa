<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Documento adjunto a una actuación de CPNU. Dato público compartido. */
class Documento extends Model
{
    protected $table = 'documentos';

    protected $fillable = [
        'actuacion_id',
        'cpnu_id_reg_documento',
        'nombre',
        'descripcion',
        'tipo',
        'fecha_carga',
        'url_descarga',
    ];

    protected function casts(): array
    {
        return ['fecha_carga' => 'datetime'];
    }

    public function actuacion(): BelongsTo
    {
        return $this->belongsTo(Actuacion::class);
    }
}
