<?php

namespace App\Models;

use App\Models\Concerns\FechasMonotonas;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/** Dato público compartido entre organizaciones (sin organizacion_id). */
class Caso extends Model
{
    use FechasMonotonas;

    protected $fillable = ['radicado_base'];

    protected function casts(): array
    {
        return [
            'solo_portal' => 'boolean',
            'fijacion_recalculada_at' => 'datetime',
            'ultima_revision_at' => 'datetime',
            'ultima_revision_cpnu_at' => 'datetime',
            'ultima_revision_portal_at' => 'datetime',
            'ultima_novedad_at' => 'datetime',
        ];
    }

    public function instancias(): HasMany
    {
        return $this->hasMany(Instancia::class);
    }

    public function publicaciones(): BelongsToMany
    {
        return $this->belongsToMany(Publicacion::class, 'caso_publicacion', 'caso_id', 'publicacion_id')
            ->withPivot('instancia_id', 'asignacion')
            ->withTimestamps();
    }

    public function revisiones(): HasMany
    {
        return $this->hasMany(Revision::class);
    }

    /**
     * Revisión exitosa (ok o sin_cambios) de una fuente ('cpnu' o 'portal') que empezó en
     * $inicio: ultima_revision_{fuente}_at y ultima_revision_at. Nunca retroceden.
     */
    public function marcarRevision(string $fuente, CarbonInterface $inicio): void
    {
        if (! in_array($fuente, ['cpnu', 'portal'], true)) {
            throw new InvalidArgumentException("Fuente sin columna de revisión: {$fuente}");
        }
        $this->adelantarFecha("ultima_revision_{$fuente}_at", $inicio);
        $this->adelantarFecha('ultima_revision_at', $inicio);
    }

    /**
     * Se halló algo nuevo del caso (actuación, fila de caso_publicacion o instancia). Se llama
     * dentro de la misma transacción que crea la fila. Nunca retrocede.
     */
    public function marcarNovedad(CarbonInterface $cuando): void
    {
        $this->adelantarFecha('ultima_novedad_at', $cuando);
    }
}
