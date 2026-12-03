<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Fuentes\Cpnu\ProcesoPrivadoCpnu;
use App\Models\Actuacion;
use App\Models\Instancia;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    /**
     * Días (desde su registro) en que una actuación guardada sin documento se vuelve a pedir: CPNU a
     * veces publica la actuación antes que su documento.
     */
    public const DIAS_DOCUMENTO_TARDIO = 5;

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
            // Actuaciones guardadas sin documento que CPNU ya trae con documento (id local => true).
            'con_documentos' => [],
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
            || self::conDocumentoPendiente($instancia)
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

    /** Actuaciones guardadas sin documento y registradas en los últimos DIAS_DOCUMENTO_TARDIO días (Bogotá). */
    private static function pendientesDeDocumento(Instancia $instancia): HasMany
    {
        $desde = now((string) config('app.display_timezone', 'America/Bogota'))->subDays(self::DIAS_DOCUMENTO_TARDIO)->toDateString();

        return $instancia->actuaciones()->where('con_documentos', false)->where('fecha_registro', '>=', $desde);
    }

    /** ¿Tiene una actuación reciente sin documento? Entonces se vuelven a pedir sus actuaciones. */
    public static function conDocumentoPendiente(Instancia $instancia): bool
    {
        return self::pendientesDeDocumento($instancia)->exists();
    }

    private function pedirActuaciones(array &$plan, ?Instancia $instancia, ClienteCpnu $cpnu, ResultadoRecoleccion $r): void
    {
        $p = $plan['proceso'];
        // Refresco completo: todas las actuaciones (un auto registrado tarde puede quedar debajo de la última conocida).
        $ultimoConocido = $instancia === null || $plan['completo'] ? null : $this->hastaDonde($instancia);

        $res = $cpnu->actuacionesHasta($p->idProceso, $ultimoConocido === null ? null : (int) $ultimoConocido);
        if (! $res->encontroConocido) {
            $r->aviso('cpnu', "Proceso {$p->idProceso}: no se encontró la última actuación conocida ({$ultimoConocido}); se revisaron todas.");
        }

        // Debajo de la última conocida, en su misma página, puede venir una registrada tarde con fecha
        // vieja (CPNU ordena por fecha de la actuación): también cuenta si no está guardada.
        $vistas = [...$res->restoPagina, ...$res->actuaciones];
        $ids = array_map(fn ($a) => $a->idRegActuacion, $vistas);
        $guardadas = Actuacion::whereIn('cpnu_id_reg_actuacion', $ids)->get(['id', 'cpnu_id_reg_actuacion', 'con_documentos'])
            ->keyBy(fn (Actuacion $a) => (int) $a->cpnu_id_reg_actuacion);
        $conocidas = $guardadas->all();

        $nuevas = [];
        foreach ($vistas as $a) {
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

        // Ya guardadas sin documento que CPNU ahora trae con documento: se marcan y se piden.
        foreach ($vistas as $a) {
            $g = $guardadas->get($a->idRegActuacion);
            if ($g === null || $g->con_documentos || ! $a->conDocumentos || isset($plan['con_documentos'][$g->id]) || $this->cupoDocumentos <= 0) {
                continue;
            }
            $plan['con_documentos'][$g->id] = true;
            $this->cupoDocumentos--;
            try {
                $plan['reintentos'][$g->id] = $this->documentosConUrl($a->idRegActuacion, $cpnu, $plan);
            } catch (ErrorFuente $e) {
                self::relanzarSiLimitado($e);
                $plan['reintentos'][$g->id] = null;
                $r->secundario('cpnu', $e->tipo, "Documentos de la actuación {$a->idRegActuacion}: {$e->getMessage()}");
            }
        }
    }

    /**
     * Última actuación conocida hasta la que se piden las nuevas: la primera en el orden de CPNU
     * (fecha de la actuación desc, consecutivo desc), no la de mayor consecutivo, porque una
     * registrada tarde con fecha vieja tiene consecutivo alto y queda abajo en la lista. Con
     * actuaciones recientes sin documento, la que sigue debajo de la más baja de ellas en ese
     * orden: así CPNU las vuelve a listar y se ve si ya adjuntó el documento. Sin una, null (todas).
     */
    private function hastaDonde(Instancia $instancia): ?string
    {
        $orden = fn ($q, string $dir) => $q->orderBy('fecha_actuacion', $dir)->orderBy('cons_actuacion', $dir)->orderBy('cpnu_id_reg_actuacion', $dir);
        // Las pendientes sin fecha o sin consecutivo no tienen lugar en ese orden: no bajan la referencia
        // (si no, cada revisión pediría toda la lista durante DIAS_DOCUMENTO_TARDIO días).
        $pendiente = $orden(self::pendientesDeDocumento($instancia)->whereNotNull('fecha_actuacion')->whereNotNull('cons_actuacion'), 'asc')
            ->first(['fecha_actuacion', 'cons_actuacion']);
        $q = $instancia->actuaciones();
        if ($pendiente !== null) {
            $fecha = $pendiente->getRawOriginal('fecha_actuacion');
            $cons = $pendiente->cons_actuacion;
            $q->where(fn ($w) => $w->where('fecha_actuacion', '<', $fecha)
                ->orWhere(fn ($m) => $m->where('fecha_actuacion', $fecha)->where('cons_actuacion', '<', $cons)));
        }
        $id = $orden($q, 'desc')->value('cpnu_id_reg_actuacion');

        return $id === null ? null : (string) $id;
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
