<?php

namespace App\Presentacion;

use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\DespachadorNovedades;
use App\Recoleccion\MonitorDisponibilidad;
use App\Recoleccion\PlanificadorRecoleccion;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
            'seguimientos' => $this->seguimientos(),
            'fallidos' => $this->fallidos(),
            'barrido' => $this->barrido(),
        ];
    }

    /**
     * Lotes de seguimiento en la cola, por fuente (cuántos y cuándo queda disponible el próximo).
     *
     * @return list<array{fuente: string, nombre: string, lotes: int, proximo: ?CarbonInterface}>
     */
    private function seguimientos(): array
    {
        return array_map(fn (string $fuente) => [
            'fuente' => $fuente,
            'nombre' => MonitorDisponibilidad::nombre($fuente),
            'lotes' => $this->planificador->seguimientosPendientes($fuente),
            'proximo' => $this->planificador->proximoSeguimiento($fuente),
        ], MonitorDisponibilidad::FUENTES);
    }

    /**
     * Trabajos fallidos de la cola de recolección: solo el conteo y la hora del último (nunca el
     * payload ni la excepción, que llevan ids de casos o radicados).
     *
     * @return array{total: int, ultimo: ?CarbonInterface}
     */
    private function fallidos(): array
    {
        $fila = DB::connection(config('queue.failed.database'))
            ->table((string) config('queue.failed.table', 'failed_jobs'))
            ->where('queue', (string) config('fuentes.recoleccion.cola', 'recoleccion'))
            ->selectRaw('count(*) as total, max(failed_at) as ultimo')
            ->first();

        return [
            'total' => (int) ($fila->total ?? 0),
            'ultimo' => empty($fila->ultimo) ? null : Carbon::parse($fila->ultimo),
        ];
    }

    /**
     * Último barrido matutino (BarridoMatutino::verificar(), guardado en la caché): solo conteos.
     *
     * @return array<string, mixed>|null
     */
    private function barrido(): ?array
    {
        $res = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        $despacho = Cache::get(BarridoMatutino::CLAVE_DESPACHO);
        if (! is_array($res)) {
            return is_array($despacho) ? ['despacho' => $despacho, 'verificado' => false] : null;
        }
        $fuentes = array_map(fn (string $f) => [
            'nombre' => MonitorDisponibilidad::nombre($f),
            'consultados' => (int) ($res['consultados'][$f] ?? 0),
            'casos' => (int) ($res['casos'] ?? 0),
        ], MonitorDisponibilidad::FUENTES);

        return [
            'verificado' => true,
            'fecha' => Carbon::createFromFormat('Y-m-d', (string) $res['fecha'])->format('d/m/Y'),
            'a_tiempo' => (bool) $res['a_tiempo'],
            'fuentes' => $fuentes,
            'capacidad' => (int) ($res['capacidad'] ?? 0),
            'minutos_estimados' => (int) ($res['minutos_estimados'] ?? 0),
            'excede_capacidad' => (bool) ($res['excede_capacidad'] ?? false),
            'despacho' => is_array($despacho) ? $despacho : null,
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
