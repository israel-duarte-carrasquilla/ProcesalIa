<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fila de un estado leído de su PDF, solo de radicados de casos seguidos (Plan 2c). Dato público
 * compartido (sin organizacion_id).
 *
 * asignacion: automatica (estado completo y una sola instancia, o confirmada por CPNU),
 * automatica_media (CPNU no muestra nada y el radicado y el juzgado coinciden con una sola
 * instancia seguida) o por_revisar.
 */
class EstadoFila extends Model
{
    public const AUTOMATICA = 'automatica';

    public const AUTOMATICA_MEDIA = 'automatica_media';

    public const POR_REVISAR = 'por_revisar';

    protected $table = 'estado_filas';

    protected $fillable = [
        'publicacion_id',
        'caso_id',
        'instancia_id',
        'radicado',
        'fecha_estado',
        'fecha_auto',
        'anotacion',
        'anotacion_hash',
        'asignacion',
        'confirmada_cpnu_at',
    ];

    public static function hash(string $anotacion): string
    {
        return sha1($anotacion);
    }

    protected function casts(): array
    {
        return [
            'fecha_estado' => 'date',
            'fecha_auto' => 'date',
            'confirmada_cpnu_at' => 'datetime',
        ];
    }

    public function publicacion(): BelongsTo
    {
        return $this->belongsTo(Publicacion::class);
    }

    public function caso(): BelongsTo
    {
        return $this->belongsTo(Caso::class);
    }

    public function instancia(): BelongsTo
    {
        return $this->belongsTo(Instancia::class);
    }
}
