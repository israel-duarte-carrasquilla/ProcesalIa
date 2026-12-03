<?php

namespace App\Presentacion;

use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\ConfirmacionContinua;
use App\Recoleccion\DespachadorNovedades;
use App\Recoleccion\EstadosDelDia;
use App\Recoleccion\MonitorDisponibilidad;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\TurnoCargaInicial;
use Carbon\CarbonInterface;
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
        private readonly LectorEstadosRecolector $estados,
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
                ->paginate(self::INCIDENTES_POR_PAGINA)->withQueryString(),
            'revisiones' => $this->revisionesUltimas24h(),
            'novedades' => ['pendientes' => $this->novedades->pendientes(), 'agotadas' => $this->novedades->agotadas()],
            'lotesPendientes' => $this->planificador->lotesPendientes(),
            'seguimientos' => $this->seguimientos(),
            'fallidos' => $this->fallidos(),
            'barrido' => $this->barrido(),
            'confirmacion' => $this->confirmacion(),
            'cargaInicialPendientes' => TurnoCargaInicial::pendientes(),
        ] + $this->estados->resumen();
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
     * Última verificación 08:00–09:50 (BarridoMatutino::verificar(), en la caché): solo conteos.
     *
     * @return array<string, mixed>|null
     */
    private function barrido(): ?array
    {
        $res = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        if (! is_array($res) || ! isset($res['cubiertos_por_estado'])) {
            return null;
        }
        $nombres = [
            EstadosDelDia::LEIDO => 'Estado leído', EstadosDelDia::SIN_ESTADO => 'Sin estado',
            EstadosDelDia::PREFIJO_VIEJO => 'Prefijo sin resultados', EstadosDelDia::SIN_FORMATO => 'Sin formato',
            EstadosDelDia::FALLIDO => 'Fallidos', BarridoMatutino::SIN_CONSULTAR => 'Sin consultar', BarridoMatutino::SIN_PREFIJO => 'Sin prefijo',
            BarridoMatutino::SIN_PREFIJO_POSIBLE => 'Sin prefijo posible (títulos sin nombre; por radicado)',
        ];

        return [
            'fecha' => Carbon::createFromFormat('Y-m-d', (string) $res['fecha'])->format('d/m/Y'),
            'a_tiempo' => (bool) $res['a_tiempo'],
            'casos' => (int) $res['casos'],
            'por_estado' => (int) $res['cubiertos_por_estado'],
            'por_radicado' => (int) $res['cubiertos_por_radicado'],
            'sin_revisar' => (int) $res['sin_revisar'],
            'juzgados' => array_map(fn (string $k) => ['nombre' => $nombres[$k], 'total' => (int) ($res['juzgados'][$k] ?? 0)], array_keys($nombres)),
        ];
    }

    /**
     * Último lote de la confirmación continua (ConfirmacionContinua::despachar(), en la caché).
     *
     * @return array<string, mixed>|null
     */
    private function confirmacion(): ?array
    {
        $res = Cache::get(ConfirmacionContinua::CLAVE_RESULTADO);
        if (! is_array($res)) {
            return null;
        }

        return [
            'despachado_at' => Carbon::parse((string) $res['despachado_at']),
            'habil' => (bool) $res['habil'],
            'casos' => (int) $res['casos'],
            'necesarios' => (int) $res['necesarios'],
            'capacidad' => (int) $res['capacidad'],
            'encolados' => (int) $res['encolados'],
            'deficit' => (int) $res['deficit'],
            'segundos_por_caso' => (float) $res['segundos_por_caso'],
            // Lectura nocturna de la página de actuaciones (RevisionTardias); sin la clave: resultado anterior.
            'tardias_por_leer' => (int) ($res['tardias_por_leer'] ?? 0),
            'tardias_encoladas' => (int) ($res['tardias_encoladas'] ?? 0),
            'tardias_pendientes' => (int) ($res['tardias_pendientes'] ?? 0),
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
