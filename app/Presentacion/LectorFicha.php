<?php

namespace App\Presentacion;

use App\Models\Instancia;
use App\Models\Revision;
use App\Models\Seguimiento;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

/**
 * Consultas de la ficha del caso. Todo sale de Seguimiento::instancias() (solo terminaciones
 * seguidas) y todo se carga por adelantado: el número de consultas no depende de cuántas
 * actuaciones, documentos o partes haya.
 */
final class LectorFicha
{
    public const ACTUACIONES_EN_FICHA = 50;

    public const PUBLICACIONES_EN_FICHA = 50;

    public const ACTUACIONES_POR_PAGINA = 100;

    public const PUBLICACIONES_POR_PAGINA = 50;

    /**
     * soloPortal: casos.solo_portal y ninguna instancia seguida (CPNU no conoce el caso; se
     * vigila solo en el portal y sus publicaciones quedan sin asignar).
     *
     * @return array{instancias: Collection<int, Instancia>, sinAsignar: Collection, sinAsignarTotal: int, revisiones: array<string, Carbon>, soloPortal: bool}
     */
    public function ficha(Seguimiento $seguimiento): array
    {
        $casoId = $seguimiento->caso_id;

        $instancias = $seguimiento->instancias()
            ->with([
                'sujetos' => fn ($q) => $q->orderBy('id'),
                'actuaciones' => fn ($q) => $this->conDetalle($this->ordenar($q))->limit(self::ACTUACIONES_EN_FICHA),
                // Solo filas de caso_publicacion de este caso asignadas a una instancia seguida.
                'publicaciones' => fn ($q) => $this->ordenarPublicaciones($q->wherePivot('caso_id', $casoId))
                    ->limit(self::PUBLICACIONES_EN_FICHA),
            ])
            ->withCount([
                'actuaciones',
                'publicaciones' => fn ($q) => $q->where('caso_publicacion.caso_id', $casoId),
            ])
            ->get();

        $sinAsignar = $this->ordenarPublicaciones($this->sinAsignarQuery($seguimiento))
            ->limit(self::PUBLICACIONES_EN_FICHA)
            ->get();

        return [
            'instancias' => $instancias,
            'sinAsignar' => $sinAsignar,
            // Siempre una consulta (no condicional): el número de consultas no depende de los datos.
            'sinAsignarTotal' => $this->sinAsignarQuery($seguimiento)->count(),
            'revisiones' => $this->ultimasRevisiones($casoId),
            'soloPortal' => $instancias->isEmpty() && (bool) $seguimiento->caso->solo_portal,
        ];
    }

    /** Publicaciones del caso sin instancia asignada (caso_publicacion.instancia_id null), de a 50. */
    public function sinAsignar(Seguimiento $seguimiento): LengthAwarePaginator
    {
        return $this->ordenarPublicaciones($this->sinAsignarQuery($seguimiento))
            ->paginate(self::PUBLICACIONES_POR_PAGINA);
    }

    /** instancia_id null = sin asignar / por revisar (nunca una instancia no seguida). */
    private function sinAsignarQuery(Seguimiento $seguimiento): BelongsToMany
    {
        return $seguimiento->caso->publicaciones()->wherePivotNull('instancia_id');
    }

    private function ordenarPublicaciones(Builder|Relation $q): Builder|Relation
    {
        return $q->orderByDesc('subida_at')->orderByDesc('publicaciones.id');
    }

    /**
     * Una instancia seguida con todas sus actuaciones, de a 100. 404 si no es de Seguimiento::instancias().
     *
     * @return array{instancia: Instancia, actuaciones: LengthAwarePaginator, publicaciones: LengthAwarePaginator, revisiones: array<string, Carbon>}
     */
    public function instancia(Seguimiento $seguimiento, int $instanciaId): array
    {
        $instancia = $seguimiento->instancias()
            ->whereKey($instanciaId)
            ->with(['sujetos' => fn ($q) => $q->orderBy('id')])
            ->withCount('actuaciones')
            ->firstOrFail();

        return [
            'instancia' => $instancia,
            'actuaciones' => $this->conDetalle($this->ordenar($instancia->actuaciones()))
                ->paginate(self::ACTUACIONES_POR_PAGINA)->withQueryString(),
            'publicaciones' => $this->ordenarPublicaciones($instancia->publicaciones()->wherePivot('caso_id', $seguimiento->caso_id))
                ->paginate(self::PUBLICACIONES_POR_PAGINA, ['*'], 'pub_page')->withQueryString(),
            'revisiones' => $this->ultimasRevisiones($seguimiento->caso_id),
        ];
    }

    /** @return array<string, Carbon> fuente => última revisión (UTC) */
    private function ultimasRevisiones(int $casoId): array
    {
        return Revision::query()
            ->where('caso_id', $casoId)
            ->groupBy('fuente')
            ->selectRaw('fuente, max(inicio) as ultima')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($fila) => [$fila->fuente => Carbon::parse($fila->ultima, 'UTC')])
            ->all();
    }

    /** Más nuevas primero. */
    private function ordenar(Builder|Relation $q): Builder|Relation
    {
        return $q->orderByDesc('fecha_actuacion')->orderByDesc('cons_actuacion')->orderByDesc('actuaciones.id');
    }

    private function conDetalle(Builder|Relation $q): Builder|Relation
    {
        return $q->with([
            'documentos' => fn ($d) => $d->orderBy('id'),
            'publicaciones' => fn ($p) => $p->orderBy('publicaciones.id'),
        ]);
    }
}
