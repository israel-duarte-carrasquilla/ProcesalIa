<?php

namespace App\Models;

use App\Models\Concerns\FechasMonotonas;
use App\Models\Concerns\PerteneceAOrganizacion;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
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
            'despacho_confirmado_at' => 'datetime',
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

    /**
     * Horas tras la primera instancia vista después de la confirmación en las que CPNU sigue
     * cargando el caso (la carga inicial trae todas sus instancias en una reconciliación).
     */
    public const VENTANA_CARGA_INICIAL_HORAS = 1;

    /**
     * Juzgado actual confirmado por caso (Plan 2c, Task 9): el cod_despacho_confirmado de sus
     * seguimientos activos hoy, solo si todos los vigentes dicen el mismo (varias organizaciones
     * pueden seguir el mismo caso; ante la contradicción, ninguno). Dos consultas.
     *
     * Vigencia (la confirmación envejece con un traslado): deja de valer cuando CPNU muestra una
     * instancia nueva creada después de despacho_confirmado_at, salvo la carga inicial:
     * - si el caso ya tenía instancias al confirmar, cualquier instancia posterior la vence;
     * - si no, valen las de la primera carga (hasta VENTANA_CARGA_INICIAL_HORAS después de la
     *   primera instancia) y la vence una creada más tarde.
     *
     * @param  list<int>  $casoIds
     * @return array<int, string> caso_id => código de 12 dígitos
     */
    public static function codigosConfirmados(array $casoIds): array
    {
        if ($casoIds === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $casoIds)));
        $confirmaciones = static::sinAislamiento()->activoHoy()
            ->whereIn('caso_id', $ids)
            ->whereNotNull('cod_despacho_confirmado')
            ->toBase()
            ->get(['caso_id', 'cod_despacho_confirmado', 'despacho_confirmado_at']);
        if ($confirmaciones->isEmpty()) {
            return [];
        }
        $instancias = DB::table('instancias')
            ->whereIn('caso_id', $confirmaciones->pluck('caso_id')->unique()->values()->all())
            ->groupBy('caso_id')
            ->selectRaw('caso_id, min(created_at) as primera, max(created_at) as ultima')
            ->get()->keyBy(fn ($f) => (int) $f->caso_id);

        $porCaso = [];
        foreach ($confirmaciones as $c) {
            $caso = (int) $c->caso_id;
            if (! self::confirmacionVigente($c->despacho_confirmado_at, $instancias->get($caso))) {
                continue;
            }
            $porCaso[$caso][(string) $c->cod_despacho_confirmado] = true;
        }

        return array_map(fn (array $c) => (string) array_key_first($c), array_filter($porCaso, fn (array $c) => count($c) === 1));
    }

    /** @param  ?object  $instancias  {primera, ultima} created_at de las instancias del caso */
    private static function confirmacionVigente(mixed $confirmadaAt, ?object $instancias): bool
    {
        if ($instancias === null || $instancias->ultima === null) {
            return true;
        }
        if ($confirmadaAt === null) {
            return false;
        }
        $confirmada = Carbon::parse($confirmadaAt);
        $primera = Carbon::parse($instancias->primera);
        $ultima = Carbon::parse($instancias->ultima);
        if ($primera->lte($confirmada)) {
            return $ultima->lte($confirmada);
        }

        return $ultima->lte($primera->copy()->addHours(self::VENTANA_CARGA_INICIAL_HORAS));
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
