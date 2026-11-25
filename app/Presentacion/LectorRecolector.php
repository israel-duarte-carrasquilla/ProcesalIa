<?php

namespace App\Presentacion;

use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Recoleccion\DespachadorNovedades;
use App\Recoleccion\MonitorDisponibilidad;
use App\Recoleccion\PlanificadorRecoleccion;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Datos de /plataforma/recolector. Solo datos operativos de las fuentes: ninguna consulta
 * devuelve radicados, casos, partes ni organizaciones (ni los mensajes de error, que podrían
 * citar un radicado).
 */
final class LectorRecolector
{
    public const INCIDENTES_POR_PAGINA = 25;

    public function __construct(
        private readonly DespachadorNovedades $novedades,
        private readonly PlanificadorRecoleccion $planificador,
    ) {}

    /** @return array<string, mixed> */
    public function resumen(): array
    {
        return [
            'fuentes' => $this->fuentes(),
            'incidentes' => IncidenteFuente::query()
                ->select(['id', 'fuente', 'inicio_at', 'fin_at', 'duracion_segundos', 'aviso_caida_at', 'usuarios_avisados',
                    'aviso_restablecimiento_at', 'usuarios_avisados_restablecimiento', 'restablecimiento_omitido', 'ultimo_http_status'])
                ->orderByDesc('inicio_at')->orderByDesc('id')
                ->paginate(self::INCIDENTES_POR_PAGINA),
            'revisiones' => $this->revisionesUltimas24h(),
            'novedades' => ['pendientes' => $this->novedades->pendientes(), 'agotadas' => $this->novedades->agotadas()],
            'lotesPendientes' => $this->planificador->lotesPendientes(),
        ];
    }

    /**
     * @return list<array{fuente: string, nombre: string, caida_desde: mixed, ultima_verificacion: mixed,
     *     fallos: int, exitos: int, errores_internos: int, sin_datos: bool}>
     */
    private function fuentes(): array
    {
        $estados = EstadoFuente::query()
            ->get(['fuente', 'fallos_consecutivos', 'exitos_consecutivos', 'errores_internos_consecutivos', 'ultimo_ok_at', 'ultimo_fallo_at'])
            ->keyBy('fuente');
        $abiertos = IncidenteFuente::query()->whereNull('fin_at')->orderBy('inicio_at')->get(['fuente', 'inicio_at'])->unique('fuente')->keyBy('fuente');

        return array_map(function (string $fuente) use ($estados, $abiertos) {
            $e = $estados->get($fuente);

            return [
                'fuente' => $fuente,
                'nombre' => MonitorDisponibilidad::nombre($fuente),
                'caida_desde' => $abiertos->get($fuente)?->inicio_at,
                'ultima_verificacion' => $e === null ? null : collect([$e->ultimo_ok_at, $e->ultimo_fallo_at])->filter()->max(),
                'fallos' => (int) $e?->fallos_consecutivos,
                'exitos' => (int) $e?->exitos_consecutivos,
                'errores_internos' => (int) $e?->errores_internos_consecutivos,
                'sin_datos' => $e === null,
            ];
        }, MonitorDisponibilidad::FUENTES);
    }

    /** Conteos por fuente × resultado × error_tipo (sin caso_id ni mensajes). */
    private function revisionesUltimas24h(): Collection
    {
        return Revision::query()->toBase()
            ->where('inicio', '>=', now()->subDay())
            ->groupBy('fuente', 'resultado', 'error_tipo')
            ->orderBy('fuente')->orderBy('resultado')->orderBy('error_tipo')
            ->selectRaw('fuente, resultado, error_tipo, count(*) as total')
            ->get();
    }
}
