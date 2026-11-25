<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dato público compartido entre organizaciones. */
class Sujeto extends Model
{
    protected $table = 'sujetos';

    protected $fillable = [
        'instancia_id',
        'cpnu_id_reg_sujeto',
        'tipo_sujeto',
        'nombre',
        'nombre_normalizado',
        'es_emplazado',
        'identificacion_fuente',
    ];

    protected function casts(): array
    {
        return ['es_emplazado' => 'boolean'];
    }

    public function instancia(): BelongsTo
    {
        return $this->belongsTo(Instancia::class);
    }
}
