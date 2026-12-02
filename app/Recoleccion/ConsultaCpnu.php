<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Fuentes\Cpnu\ProcesoPrivadoCpnu;
use App\Models\Actuacion;
use App\Models\Instancia;

/**
 * Fase de consulta de CPNU para un radicado (sin transacción abierta): arma el plan de cada
 * proceso (detalle, sujetos, actuaciones nuevas y documentos), con el tope de consultas de
 * documentos por radicado y corrida (fuentes.recoleccion.max_documentos_por_corrida). Con
 * $completo (refresco semanal de la revisión ligera) pide detalle, sujetos y todas las actuaciones.
 * ReconciliadorCpnu lo escribe después.
 */
final class ConsultaCpnu
{
    /** Días hacia atrás de una última actuación "reciente" (actuacionReciente()). */
    public const DIAS_RECIENTES = 3;

    /** Consultas de documentos de CPNU que aún se pueden hacer para el radicado en curso. */
    private int $cupoDocumentos = 0;

    /** Al empezar cada radicado. */
    public function reiniciarCupo(): void
    {
        $this->cupoDocumentos = max(0, (int) config('fuentes.recoleccion.max_documentos_por_corrida', 20));
    }

    /** Un límite de CPNU no es una falla secundaria: corta la consulta del proceso. */
    private static function relanzarSiLimitado(ErrorFuente $e): void
    {
        if ($e->tipo === ErrorFuente::LIMITADO) {
            throw $e;
        }
    }

    /**
     * Pide a CPNU lo que haga falta para un proceso.
     *
     * diferidos: idRegActuacion cuyos documentos no se pidieron por el tope de la corrida.
     *
     * privado: proceso privado en CPNU (por la búsqueda o porque el Detalle respondió 404
     * "proceso privado"); no se pide nada más y la instancia se crea con los datos de la búsqueda.
     *
     * @return array{proceso: ProcesoCpnu, instancia: ?Instancia, privado: bool, detalle: ?DetalleCpnu, sujetos: ?array, actuaciones: ?array, documentos: array<int, array>, diferidos: array<int, true>, reintentos: array<int, ?array>, urls: array<int, string>}
     */
    public function planProceso(ProcesoCpnu $p, ClienteCpnu $cpnu, ResultadoRecoleccion $r, bool $completo = false, bool $soloActuaciones = false, bool $forzarActuaciones = false): array
    {
        $instancia = Instancia::where('cpnu_id_proceso', (string) $p->idProceso)->first();
        $plan = [
            'proceso' => $p, 'instancia' => $instancia, 'privado' => $p->esPrivado, 'detalle' => null, 'sujetos' => null,
            'actuaciones' => null, 'documentos' => [], 'diferidos' => [], 'reintentos' => [], 'urls' => [],
            // Refresco semanal (RefrescoSemanal): detalle, sujetos y todas las actuaciones.
            'completo' => $completo,
        ];

        // Privado: CPNU niega Detalle, Sujetos, Actuaciones y Documentos (404). No se piden.
        if ($p->esPrivado) {
            return $plan;
        }

        if ($soloActuaciones && $instancia !== null && ! $completo) {
            // Revisión ligera con actuación reciente: solo las actuaciones nuevas, sin detalle ni sujetos.
            $this->pedirActuaciones($plan, $instancia, $cpnu, $r);

            return $plan;
        }

        $refrescarDetalle = $completo
            || $instancia === null
            || $instancia->detalle_revisado_at === null
            || $instancia->detalle_revisado_at->lt(now()->subHours(24));

        if ($refrescarDetalle) {
            try {
                $plan['detalle'] = $cpnu->detalle($p->idProceso);
            } catch (ProcesoPrivadoCpnu $e) {
                $r->aviso('cpnu', "Proceso {$p->idProceso}: la búsqueda no lo marca privado pero CPNU niega su detalle por ser privado; se vigila en el portal.");
                $plan['privado'] = true;
                $plan['detalleNegado'] = true;

                return $plan;
            }
            if ($instancia === null && trim((string) $plan['detalle']->codDespachoCompleto) === '') {
                throw new ErrorFuente(ErrorFuente::FORMATO, 'Detalle sin codDespachoCompleto; no se crea la instancia (identidad = radicado + despacho).');
            }
        }

        if ($refrescarDetalle) {
            try {
                $plan['sujetos'] = $cpnu->sujetos($p->idProceso);
            } catch (ErrorFuente $e) {
                self::relanzarSiLimitado($e);
                $r->secundario('cpnu', $e->tipo, "Sujetos del proceso {$p->idProceso}: {$e->getMessage()}");
            }
        }

        $pedirActuaciones = $completo
            || $forzarActuaciones
            || $instancia === null
            || self::actuacionReciente($instancia)
            || $instancia->ultima_actuacion_fecha?->format('Y-m-d') !== $p->fechaUltimaActuacion
            || $instancia->ultima_revision_at === null
            || $instancia->ultima_revision_at->lt(now()->subHours(24));

        if ($pedirActuaciones) {
            $this->pedirActuaciones($plan, $instancia, $cpnu, $r);
        }

        if ($instancia !== null) {
            $this->pedirDocumentosPendientes($plan, $instancia, $cpnu, $r);
        }

        return $plan;
    }

    /**
     * ¿La última actuación guardada es de los últimos DIAS_RECIENTES días (Bogotá)? Entonces se piden
     * las actuaciones nuevas aunque fechaUltimaActuacion no cambie: un segundo auto registrado después
     * con la misma fecha no la cambia.
     */
    public static function actuacionReciente(Instancia $instancia): bool
    {
        $f = $instancia->ultima_actuacion_fecha?->format('Y-m-d');

        return $f !== null && $f >= now((string) config('app.display_timezone', 'America/Bogota'))->subDays(self::DIAS_RECIENTES)->toDateString();
    }

    private function pedirActuaciones(array &$plan, ?Instancia $instancia, ClienteCpnu $cpnu, ResultadoRecoleccion $r): void
    {
        $p = $plan['proceso'];
        // Refresco completo: todas las actuaciones (un auto registrado tarde puede quedar debajo de la última conocida).
        $ultimoConocido = $instancia === null || $plan['completo'] ? null : $instancia->actuaciones()
            ->orderByDesc('cons_actuacion')
            ->orderByDesc('fecha_registro')
            ->orderByDesc('cpnu_id_reg_actuacion')
            ->value('cpnu_id_reg_actuacion');

        $res = $cpnu->actuacionesHasta($p->idProceso, $ultimoConocido === null ? null : (int) $ultimoConocido);
        if (! $res->encontroConocido) {
            $r->aviso('cpnu', "Proceso {$p->idProceso}: no se encontró la última actuación conocida ({$ultimoConocido}); se revisaron todas.");
        }

        $ids = array_map(fn ($a) => $a->idRegActuacion, $res->actuaciones);
        $conocidas = array_flip(array_map('intval', Actuacion::whereIn('cpnu_id_reg_actuacion', $ids)->pluck('cpnu_id_reg_actuacion')->all()));

        $nuevas = [];
        foreach ($res->actuaciones as $a) {
            if (! isset($conocidas[$a->idRegActuacion]) && ! isset($nuevas[$a->idRegActuacion])) {
                $nuevas[$a->idRegActuacion] = $a;
            }
        }
        $plan['actuaciones'] = array_values($nuevas);

        foreach ($plan['actuaciones'] as $a) {
            if (! $a->conDocumentos) {
                continue;
            }
            if ($this->cupoDocumentos <= 0) {
                $plan['diferidos'][$a->idRegActuacion] = true;

                continue;
            }
            $this->cupoDocumentos--;
            try {
                $plan['documentos'][$a->idRegActuacion] = $this->documentosConUrl($a->idRegActuacion, $cpnu, $plan);
            } catch (ErrorFuente $e) {
                self::relanzarSiLimitado($e);
                $r->secundario('cpnu', $e->tipo, "Documentos de la actuación {$a->idRegActuacion}: {$e->getMessage()}");
            }
        }
    }

    /** Actuaciones con documentos en CPNU pero sin filas en documentos: reintento con espera. */
    private function pedirDocumentosPendientes(array &$plan, Instancia $instancia, ClienteCpnu $cpnu, ResultadoRecoleccion $r): void
    {
        $pendientes = Actuacion::where('instancia_id', $instancia->id)
            ->where('con_documentos', true)
            ->where('documentos_intentos', '<', ReconciliadorCaso::MAX_INTENTOS_DOCUMENTOS)
            ->where(fn ($q) => $q->whereNull('documentos_revisados_at')->orWhere('documentos_revisados_at', '<=', now()->subHours(ReconciliadorCaso::REINTENTO_HORAS)))
            ->whereDoesntHave('documentos')
            ->orderBy('id')
            ->get(['id', 'cpnu_id_reg_actuacion']);

        foreach ($pendientes as $a) {
            if ($this->cupoDocumentos <= 0) {
                return;
            }
            $this->cupoDocumentos--;
            try {
                $plan['reintentos'][$a->id] = $this->documentosConUrl((int) $a->cpnu_id_reg_actuacion, $cpnu, $plan);
            } catch (ErrorFuente $e) {
                self::relanzarSiLimitado($e);
                $plan['reintentos'][$a->id] = null;
                $r->secundario('cpnu', $e->tipo, "Documentos de la actuación {$a->cpnu_id_reg_actuacion}: {$e->getMessage()}");
            }
        }
    }

    private function documentosConUrl(int $idRegActuacion, ClienteCpnu $cpnu, array &$plan): array
    {
        $docs = $cpnu->documentosActuacion($idRegActuacion);
        foreach ($docs as $d) {
            $plan['urls'][$d->idRegDocumento] = $cpnu->urlDescarga($d->idRegDocumento);
        }

        return $docs;
    }
}
