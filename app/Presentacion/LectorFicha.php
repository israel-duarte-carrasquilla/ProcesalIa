<?php

namespace App\Presentacion;

use App\Models\Instancia;
use App\Models\Revision;
use App\Models\Seguimiento;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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

    /**
     * @return array{instancias: Collection<int, Instancia>, sinAsignar: Collection, revisiones: array<string, Carbon>}
     */
    public function ficha(Seguimiento $seguimiento): array
    {
        $casoId = $seguimiento->caso_id;

        $instancias = $seguimiento->instancias()
            ->with([
                'sujetos' => fn ($q) => $q->orderBy('id'),
                'actuaciones' => fn ($q) => $this->conDetalle($this->ordenar($q))->limit(self::ACTUACIONES_EN_FICHA),
                // Solo filas de caso_publicacion de este caso asignadas a una instancia seguida.
                'publicaciones' => fn ($q) => $q->wherePivot('caso_id', $casoId)
                    ->orderByDesc('subida_at')->orderByDesc('publicaciones.id')
                    ->limit(self::PUBLICACIONES_EN_FICHA),
            ])
            ->withCount('actuaciones')
            ->get();

        // instancia_id null = sin asignar / por revisar (nunca una instancia no seguida).
        $sinAsignar = $seguimiento->caso->publicaciones()
            ->wherePivotNull('instancia_id')
            ->orderByDesc('subida_at')->orderByDesc('publicaciones.id')
            ->limit(self::PUBLICACIONES_EN_FICHA)
            ->get();

        return [
            'instancias' => $instancias,
            'sinAsignar' => $sinAsignar,
            'revisiones' => $this->ultimasRevisiones($casoId),
        ];
    }

    /**
     * Una instancia seguida con todas sus actuaciones, de a 100. 404 si no es de Seguimiento::instancias().
     *
     * @return array{instancia: Instancia, actuaciones: LengthAwarePaginator, revisiones: array<string, Carbon>}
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
            'actuaciones' => $this->conDetalle($this->ordenar($instancia->actuaciones()))->paginate(self::ACTUACIONES_POR_PAGINA),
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
