<?php

namespace App\Models;

use App\Models\Concerns\FechasMonotonas;
use App\Models\Concerns\PerteneceAOrganizacion;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Seguimiento extends Model
{
    use FechasMonotonas, PerteneceAOrganizacion;

    protected $table = 'seguimientos';

    protected $fillable = ['alias'];

    protected function casts(): array
    {
        return [
            'activo_desde' => 'date',
            'activo_hasta' => 'date',
            'organizacion_id' => 'integer',
            'ultima_novedad_reportada_at' => 'datetime',
        ];
    }

    /**
     * Seguimientos activos hoy (fecha de Bogotá, app.display_timezone): activo_desde <= hoy y
     * sin activo_hasta o activo_hasta >= hoy. Lo usan el planificador y el reconciliador.
     */
    public function scopeActivoHoy(Builder $query): void
    {
        $hoy = now(config('app.display_timezone'))->toDateString();
        $query->whereDate('activo_desde', '<=', $hoy)
            ->where(fn (Builder $q) => $q->whereNull('activo_hasta')->orWhereDate('activo_hasta', '>=', $hoy));
    }

    public function caso(): BelongsTo
    {
        return $this->belongsTo(Caso::class);
    }

    public function asignados(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'asignaciones', 'seguimiento_id', 'user_id')->withTimestamps();
    }

    /** Solo las instancias de las terminaciones que esta organización sigue. */
    public function instancias(): Builder
    {
        return Instancia::query()
            ->where('caso_id', $this->caso_id)
            ->whereIn('radicado', DB::table('seguimiento_radicados')->select('radicado')->where('seguimiento_id', $this->id))
            ->orderBy('radicado');
    }

    /** @return list<string> */
    public function radicados(): array
    {
        return DB::table('seguimiento_radicados')
            ->where('seguimiento_id', $this->id)
            ->orderBy('radicado')
            ->pluck('radicado')
            ->all();
    }

    /**
     * Se le reportó a esta organización (por correo o webhook) una novedad del caso en $cuando.
     * Monótona: una fecha anterior a la guardada no la cambia.
     *
     * Todavía nadie la llama: la usará el envío de avisos (Plan 4) al confirmar cada envío.
     */
    public function marcarNovedadReportada(CarbonInterface $cuando): void
    {
        $this->adelantarFecha('ultima_novedad_reportada_at', $cuando);
    }
}
