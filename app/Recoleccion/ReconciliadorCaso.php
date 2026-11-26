<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Fijacion\ActuacionDatos;
use App\Dominio\Fijacion\CalculadoraFijacion;
use App\Dominio\Fijacion\PublicacionDatos;
use App\Dominio\Fijacion\VinculadorPublicaciones;
use App\Dominio\Radicado;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\DetalleCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Fuentes\Cpnu\ProcesoPrivadoCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ParserPortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Revision;
use App\Models\Seguimiento;
use App\Models\Sujeto;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recolección de UN caso (spec 6.4): CPNU, portal y luego regla de fijación (6.5).
 *
 * - Primero se consulta la fuente (sin transacción abierta) y luego se escribe en una
 *   transacción por fuente y por radicado: una falla de CPNU no deshace lo del portal.
 * - Cada evento se guarda en novedades_pendientes dentro de la misma transacción que la fila
 *   nueva y se despacha al confirmar (bandeja de salida): nunca se pierde uno.
 * - Idempotente: las filas se identifican por los ids de la fuente; correr dos veces seguidas
 *   no crea ni emite nada.
 * - Revisiones: resultado 'error' solo cuando falla la búsqueda (buscarPorRadicado / buscar) o
 *   hay un error interno (error_tipo 'interno'; no es caída de la fuente). Las fallas
 *   secundarias (detalle, sujetos, actuaciones, documentos, PDF) dejan 'ok'/'sin_cambios' con
 *   error_tipo 'secundario'.
 * - Tope por radicado y por corrida de consultas secundarias (fuentes.recoleccion.
 *   max_documentos_por_corrida y max_vistas_por_corrida): lo que pasa del tope se guarda igual
 *   (fila nueva y evento, una sola vez) pero sin documentos / url_pdf, con intentos = 0 y sin
 *   fecha de intento, y los reintentos de las corridas siguientes lo completan.
 * - El lock por caso lo pone PlanificadorRecoleccion (quien programa las corridas).
 */
class ReconciliadorCaso
{
    public const FUENTES = ['cpnu', 'portal'];

    public const REINTENTO_HORAS = 6;

    public const MAX_INTENTOS_PDF = 5;

    public const MAX_INTENTOS_DOCUMENTOS = 3;

    public const RECALCULO_HORAS = 24;

    /** @var array<int, true> ids de actuaciones creadas en esta corrida */
    private array $actuacionesCreadas = [];

    /** Consultas de documentos de CPNU que aún se pueden hacer para el radicado en curso. */
    private int $cupoDocumentos = 0;

    private readonly BandejaSalida $bandeja;

    private readonly RecalculadorFijacion $fijacion;

    private readonly ReconciliadorPortal $portal;

    public function __construct(
        DespachadorNovedades $despachador,
        private readonly ParserPortal $parser = new ParserPortal,
        CalculadoraFijacion $calculadora = new CalculadoraFijacion,
    ) {
        $this->bandeja = new BandejaSalida($despachador);
        $this->fijacion = new RecalculadorFijacion($this->bandeja, $parser, $calculadora);
        $this->portal = new ReconciliadorPortal($this->bandeja, $parser);
    }

    /**
     * @param  list<string>  $fuentes  subconjunto de ['cpnu', 'portal'] (para saltar una fuente caída)
     */
    public function recolectar(Caso $caso, ClienteCpnu $cpnu, ClientePortal $portal, array $fuentes = self::FUENTES): ResultadoRecoleccion
    {
        $this->actuacionesCreadas = [];
        $r = new ResultadoRecoleccion;
        $radicados = $this->radicadosSeguidos($caso);

        if (in_array('cpnu', $fuentes, true)) {
            $this->conRevision($caso, 'cpnu', $r, function () use ($caso, $cpnu, $radicados, $r) {
                foreach ($radicados as $radicado) {
                    // Tras un 403/429 de CPNU (en esta corrida o en otra), no se le pide nada más.
                    if (LimiteCpnu::activo()) {
                        $r->error('cpnu', ErrorFuente::LIMITADO, "{$radicado}: ".LimiteCpnu::MENSAJE_OMITIDO);

                        continue;
                    }
                    $this->protegido($r, 'cpnu', $radicado, fn () => $this->cpnuRadicado($caso, $radicado, $cpnu, $r));
                }
                $this->protegido($r, 'cpnu', 'solo portal', fn () => $this->actualizarSoloPortal($caso, $r));
                if ($r->nuevasInstancias > 0) {
                    $this->protegido($r, 'cpnu', 'reasignación', fn () => $this->portal->reasignarPorRevisar($caso, $r));
                }
            });
        }

        if (in_array('portal', $fuentes, true)) {
            // Primera corrida del portal para el caso: ninguna revisión anterior sin error.
            $cargaInicial = ! Revision::where('caso_id', $caso->id)->where('fuente', 'portal')->where('resultado', '!=', 'error')->exists();
            $this->conRevision($caso, 'portal', $r, function () use ($caso, $portal, $radicados, $r, $cargaInicial) {
                foreach ($radicados as $radicado) {
                    $this->protegido($r, 'portal', $radicado, fn () => $this->portal->radicado($caso, $radicado, $portal, $r, $cargaInicial));
                }
            });
        }

        $this->fijacion->recalcularSiHaceFalta($caso, $r, $this->actuacionesCreadas);

        return $r;
    }

    /** @return list<string> radicados completos seguidos por seguimientos activos del caso */
    public function radicadosSeguidos(Caso $caso): array
    {
        $seguimientos = Seguimiento::sinAislamiento()
            ->where('caso_id', $caso->id)
            ->activoHoy()
            ->pluck('id');

        return DB::table('seguimiento_radicados')
            ->whereIn('seguimiento_id', $seguimientos)
            ->distinct()
            ->orderBy('radicado')
            ->pluck('radicado')
            ->filter(fn (string $rad) => str_starts_with($rad, $caso->radicado_base))
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------ infraestructura

    /** Cualquier falla inesperada se reporta, queda como 'interno' y se sigue con lo demás. */
    private function protegido(ResultadoRecoleccion $r, string $fuente, string $contexto, callable $trabajo): void
    {
        try {
            $trabajo();
        } catch (ErrorFuente $e) {
            if ($e->tipo === ErrorFuente::LIMITADO) {
                $this->limitado($r, $contexto, $e);

                return;
            }
            $r->secundario($fuente, $e->tipo, "{$contexto}: {$e->getMessage()}");
        } catch (Throwable $e) {
            report($e);
            $r->error($fuente, 'interno', "{$contexto}: ".$e::class.': '.$e->getMessage());
        }
    }

    /**
     * CPNU respondió 403/429: cuenta como falla de la fuente (error 'limitado') y empieza el
     * enfriamiento (LimiteCpnu): ni esta corrida ni las siguientes le piden nada hasta que venza.
     */
    private function limitado(ResultadoRecoleccion $r, string $contexto, ErrorFuente $e): void
    {
        LimiteCpnu::activar();
        $r->error('cpnu', ErrorFuente::LIMITADO, "{$contexto}: {$e->getMessage()}");
    }

    /** Un límite de CPNU no es una falla secundaria: corta la consulta del proceso. */
    private static function relanzarSiLimitado(ErrorFuente $e): void
    {
        if ($e->tipo === ErrorFuente::LIMITADO) {
            throw $e;
        }
    }

    private function conRevision(Caso $caso, string $fuente, ResultadoRecoleccion $r, callable $trabajo): void
    {
        $inicio = now();
        $t0 = hrtime(true);
        $antes = $r->totalNuevos();
        $desde = fn (array $porFuente) => count($porFuente[$fuente] ?? []);
        [$e0, $s0, $a0] = [$desde($r->errores), $desde($r->secundarios), $desde($r->avisos)];

        $trabajo();

        $errores = array_slice($r->errores[$fuente] ?? [], $e0);
        $secundarios = array_slice($r->secundarios[$fuente] ?? [], $s0);
        $avisos = array_slice($r->avisos[$fuente] ?? [], $a0);
        $mensajes = array_merge(array_column($errores, 'mensaje'), array_column($secundarios, 'mensaje'), $avisos);

        if ($errores !== []) {
            $resultado = 'error';
            // Una falla de la fuente prevalece sobre un error interno al informar el tipo.
            $tipos = array_column($errores, 'tipo');
            $tipo = current(array_filter($tipos, fn ($t) => $t !== 'interno')) ?: 'interno';
        } else {
            $resultado = $r->totalNuevos() > $antes ? 'ok' : 'sin_cambios';
            $tipo = $secundarios !== [] ? 'secundario' : ($avisos !== [] ? 'aviso' : null);
        }

        Revision::create([
            'fuente' => $fuente,
            'caso_id' => $caso->id,
            'inicio' => $inicio,
            'duracion_ms' => (int) round((hrtime(true) - $t0) / 1e6),
            'resultado' => $resultado,
            'error_tipo' => $tipo,
            'error_mensaje' => $mensajes === [] ? null : implode(' | ', $mensajes),
        ]);
    }

    private static function hace(int $horas): Carbon
    {
        return now()->subHours($horas);
    }

    // ------------------------------------------------------------------ CPNU

    private function cpnuRadicado(Caso $caso, string $radicado, ClienteCpnu $cpnu, ResultadoRecoleccion $r): void
    {
        try {
            $procesos = $cpnu->buscarPorRadicado($radicado);
        } catch (ErrorFuente $e) {
            $e->tipo === ErrorFuente::LIMITADO
                ? $this->limitado($r, $radicado, $e)
                : $r->error('cpnu', $e->tipo, "{$radicado}: {$e->getMessage()}");

            return;
        }

        $this->cupoDocumentos = max(0, (int) config('fuentes.recoleccion.max_documentos_por_corrida', 20));

        if ($procesos === []) {
            $r->soloPortal[] = $radicado;
            $this->bandeja->transaccion(function () use ($caso, $radicado) {
                Instancia::where('caso_id', $caso->id)->where('radicado', $radicado)->where('solo_portal', false)
                    ->get()->each(fn (Instancia $i) => $i->update(['solo_portal' => true]));
            });

            return;
        }

        // 1. Consultar la fuente (sin transacción abierta). Las fallas de un proceso son secundarias.
        $planes = [];
        foreach ($procesos as $p) {
            try {
                $planes[] = $this->planProceso($p, $cpnu, $r);
            } catch (ErrorFuente $e) {
                if ($e->tipo === ErrorFuente::LIMITADO) {
                    // Se guarda lo ya consultado y no se le pide nada más a CPNU.
                    $this->limitado($r, "{$radicado} proceso {$p->idProceso}", $e);
                    break;
                }
                $r->secundario('cpnu', $e->tipo, "{$radicado} proceso {$p->idProceso}: {$e->getMessage()}");
            }
        }

        // 2. Escribir todo lo del radicado en una transacción.
        $this->bandeja->transaccion(function () use ($caso, $radicado, $planes, $r) {
            foreach ($planes as $plan) {
                $this->aplicarPlan($caso, $radicado, $plan, $r);
            }
        });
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
    private function planProceso(ProcesoCpnu $p, ClienteCpnu $cpnu, ResultadoRecoleccion $r): array
    {
        $instancia = Instancia::where('cpnu_id_proceso', (string) $p->idProceso)->first();
        $plan = [
            'proceso' => $p, 'instancia' => $instancia, 'privado' => $p->esPrivado, 'detalle' => null, 'sujetos' => null,
            'actuaciones' => null, 'documentos' => [], 'diferidos' => [], 'reintentos' => [], 'urls' => [],
        ];

        // Privado: CPNU niega Detalle, Sujetos, Actuaciones y Documentos (404). No se piden.
        if ($p->esPrivado) {
            return $plan;
        }

        $refrescarDetalle = $instancia === null
            || $instancia->detalle_revisado_at === null
            || $instancia->detalle_revisado_at->lt(self::hace(24));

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

        $pedirActuaciones = $instancia === null
            || $instancia->ultima_actuacion_fecha?->format('Y-m-d') !== $p->fechaUltimaActuacion
            || $instancia->ultima_revision_at === null
            || $instancia->ultima_revision_at->lt(self::hace(24));

        if ($pedirActuaciones) {
            $this->pedirActuaciones($plan, $instancia, $cpnu, $r);
        }

        if ($instancia !== null) {
            $this->pedirDocumentosPendientes($plan, $instancia, $cpnu, $r);
        }

        return $plan;
    }

    private function pedirActuaciones(array &$plan, ?Instancia $instancia, ClienteCpnu $cpnu, ResultadoRecoleccion $r): void
    {
        $p = $plan['proceso'];
        $ultimoConocido = $instancia === null ? null : $instancia->actuaciones()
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
            ->where('documentos_intentos', '<', self::MAX_INTENTOS_DOCUMENTOS)
            ->where(fn ($q) => $q->whereNull('documentos_revisados_at')->orWhere('documentos_revisados_at', '<=', self::hace(self::REINTENTO_HORAS)))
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

    private function aplicarPlan(Caso $caso, string $radicado, array $plan, ResultadoRecoleccion $r): void
    {
        /** @var ProcesoCpnu $p */
        $p = $plan['proceso'];
        $detalle = $plan['detalle'];
        $instancia = $plan['instancia'];

        if ($instancia === null) {
            $radInst = $this->radicadoDeProceso($p, $radicado, $caso);
            // Privado (sin Detalle): el juzgado de radicación (12 primeros dígitos) es provisional;
            // puede no ser el actual si el proceso se trasladó.
            $provisional = $detalle === null;
            $cod = $provisional ? substr($radInst, 0, 12) : trim((string) $detalle->codDespachoCompleto);
            // Una instancia con la misma identidad (radicado + despacho) que aún no es de ningún
            // proceso de CPNU se adopta; la de otro proceso nunca.
            $instancia = Instancia::where('radicado', $radInst)->where('cod_despacho', $cod)->whereNull('cpnu_id_proceso')->first();
            if ($instancia === null) {
                if ($provisional) {
                    // El código provisional nunca choca: si el prefijo ya está tomado, P{idProceso}.
                    if ($this->ocupante($radInst, $cod) !== null) {
                        $cod = self::codigoProvisional($p->idProceso);
                    }
                } elseif (! $this->liberarCodigo($radInst, $cod, null, $r)) {
                    $r->secundario('cpnu', ErrorFuente::FORMATO, "Proceso {$p->idProceso}: otro proceso de CPNU ya tiene el radicado {$radInst} en el despacho {$cod}; no se crea la instancia.");

                    return;
                }
                $instancia = new Instancia(['caso_id' => $caso->id, 'radicado' => $radInst, 'cod_despacho' => $cod, 'cod_despacho_provisional' => $provisional]);
            }
        }

        $instancia->fill([
            'cpnu_id_proceso' => (string) $p->idProceso,
            'cpnu_id_conexion' => $p->idConexion === null ? null : (string) $p->idConexion,
            'es_privado' => $plan['privado'],
            'solo_portal' => false,
            'departamento' => TextoFuente::corto($p->departamento) ?? $instancia->departamento,
            'despacho_nombre' => $instancia->despacho_nombre ?? TextoFuente::corto($p->despacho !== '' ? $p->despacho : null),
            'fecha_proceso' => $instancia->fecha_proceso ?? $p->fechaProceso,
        ]);

        if ($detalle !== null) {
            $instancia->fill([
                'despacho_nombre' => TextoFuente::corto($detalle->despacho) ?? $instancia->despacho_nombre,
                'ponente' => TextoFuente::corto($detalle->ponente),
                'tipo_proceso' => TextoFuente::corto($detalle->tipoProceso),
                'clase_proceso' => TextoFuente::corto($detalle->claseProceso),
                'subclase_proceso' => TextoFuente::corto($detalle->subclaseProceso),
                'fecha_proceso' => $detalle->fechaProceso ?? $instancia->fecha_proceso,
                'fuente_ultima_actualizacion' => TextoFuente::corto($detalle->ultimaActualizacion),
                'detalle_revisado_at' => now(),
            ]);
            $cod = trim((string) $detalle->codDespachoCompleto);
            if ($cod !== '' && $instancia->exists && $instancia->cod_despacho_provisional) {
                $this->confirmarCodDespacho($instancia, $cod, $p, $r);
            } elseif ($cod !== '' && $instancia->exists && $instancia->cod_despacho !== $cod) {
                $r->aviso('cpnu', "Proceso {$p->idProceso}: CPNU informa otro despacho ({$cod}); se conserva {$instancia->cod_despacho}.");
            }
        }

        if ($plan['detalleNegado'] ?? false) {
            // Se vuelve a intentar el Detalle a las 24 h, no en cada corrida.
            $instancia->detalle_revisado_at = now();
        }

        if ($plan['actuaciones'] !== null) {
            $instancia->fill([
                'ultima_actuacion_fecha' => $p->fechaUltimaActuacion,
                'ultima_revision_at' => now(),
            ]);
        }

        $nueva = ! $instancia->exists;
        if ($instancia->isDirty()) {
            $instancia->save();
        }
        if ($nueva) {
            $r->nuevasInstancias++;
            $this->bandeja->encolar(new InstanciaNueva($instancia->id));
        }

        foreach ($plan['sujetos'] ?? [] as $s) {
            $sujeto = Sujeto::firstOrNew(['cpnu_id_reg_sujeto' => $s->idRegSujeto]);
            $sujeto->fill([
                'instancia_id' => $instancia->id,
                'tipo_sujeto' => TextoFuente::corto($s->tipoSujeto !== '' ? $s->tipoSujeto : null),
                'nombre' => TextoFuente::corto($s->nombreRazonSocial),
                'nombre_normalizado' => self::nombreNormalizado($s->nombreRazonSocial),
                'es_emplazado' => $s->esEmplazado,
                'identificacion_fuente' => TextoFuente::corto($s->identificacion),
            ]);
            if ($sujeto->isDirty()) {
                $sujeto->save();
            }
        }

        foreach ($plan['actuaciones'] ?? [] as $a) {
            $esFijacion = VinculadorPublicaciones::normalizar($a->actuacion) === 'fijacion estado';
            // Sobre el tope: sin intento registrado, para que el reintento la tome en la próxima corrida.
            $docsPedidos = $a->conDocumentos && ! isset($plan['diferidos'][$a->idRegActuacion]);
            $act = Actuacion::firstOrCreate(['cpnu_id_reg_actuacion' => $a->idRegActuacion], [
                'instancia_id' => $instancia->id,
                'cons_actuacion' => $a->consActuacion,
                'fecha_actuacion' => $a->fechaActuacion,
                'nombre' => TextoFuente::corto($a->actuacion),
                'anotacion' => $a->anotacion,
                'fecha_inicial' => $a->fechaInicial,
                'fecha_final' => $a->fechaFinal,
                'fecha_registro' => $a->fechaRegistro,
                'con_documentos' => $a->conDocumentos,
                'es_fijacion_estado' => $esFijacion,
                'vista_primera_vez_at' => now(),
                'documentos_revisados_at' => $docsPedidos ? now() : null,
                'documentos_intentos' => $docsPedidos ? 1 : 0,
            ]);
            if (! $act->wasRecentlyCreated) {
                continue;
            }
            $r->nuevasActuaciones++;
            $this->actuacionesCreadas[$act->id] = true;
            // Instancia creada en esta corrida: su historial es carga inicial.
            $this->bandeja->encolar(new ActuacionNueva($act->id, $esFijacion, $nueva));
            $r->nuevosDocumentos += $this->guardarDocumentos($act->id, $plan['documentos'][$a->idRegActuacion] ?? [], $plan['urls']);
        }

        foreach ($plan['reintentos'] as $actuacionId => $docs) {
            Actuacion::whereKey($actuacionId)->update([
                'documentos_revisados_at' => now(),
                'documentos_intentos' => DB::raw('documentos_intentos + 1'),
            ]);
            $r->nuevosDocumentos += $this->guardarDocumentos($actuacionId, $docs ?? [], $plan['urls']);
        }
    }

    /**
     * Instancia creada como privada (cod_despacho provisional = juzgado de radicación) que ahora
     * tiene Detalle: se toma el codDespachoCompleto. La instancia se halló por cpnu_id_proceso,
     * así que es la misma; si otra instancia ya tiene esa identidad, se conserva el provisional.
     */
    private function confirmarCodDespacho(Instancia $instancia, string $cod, ProcesoCpnu $p, ResultadoRecoleccion $r): void
    {
        if ($instancia->cod_despacho === $cod) {
            $instancia->cod_despacho_provisional = false;

            return;
        }
        if (! $this->liberarCodigo($instancia->radicado, $cod, $instancia->id, $r)) {
            $r->aviso('cpnu', "Proceso {$p->idProceso}: CPNU informa el despacho {$cod}, pero otra instancia ya lo tiene; se conserva el provisional {$instancia->cod_despacho}.");

            return;
        }
        $r->aviso('cpnu', "Proceso {$p->idProceso}: despacho provisional {$instancia->cod_despacho} corregido a {$cod} según el Detalle de CPNU.");
        $instancia->cod_despacho = $cod;
        $instancia->cod_despacho_provisional = false;
    }

    /** Instancia que ya tiene la identidad (radicado, cod_despacho), salvo $excepto. */
    private function ocupante(string $radicado, string $cod, ?int $excepto = null): ?Instancia
    {
        return Instancia::where('radicado', $radicado)->where('cod_despacho', $cod)
            ->when($excepto !== null, fn ($q) => $q->whereKeyNot($excepto))
            ->first();
    }

    /**
     * Deja libre (radicado, cod) para un código real del Detalle: si lo ocupa un código
     * provisional de otro proceso, ese pasa a P{idProceso}. false si lo ocupa un código real.
     */
    private function liberarCodigo(string $radicado, string $cod, ?int $excepto, ResultadoRecoleccion $r): bool
    {
        $ocupante = $this->ocupante($radicado, $cod, $excepto);
        if ($ocupante === null) {
            return true;
        }
        if (! $ocupante->cod_despacho_provisional || $ocupante->cpnu_id_proceso === null) {
            return false;
        }
        $nuevo = self::codigoProvisional((int) $ocupante->cpnu_id_proceso);
        $r->aviso('cpnu', "Proceso {$ocupante->cpnu_id_proceso}: su despacho provisional {$cod} es el de otro proceso según CPNU; pasa a {$nuevo}.");
        $ocupante->forceFill(['cod_despacho' => $nuevo])->save();

        return true;
    }

    /** Código provisional sin choque posible: "P" + id del proceso, al largo de cod_despacho (12). */
    private static function codigoProvisional(int $idProceso): string
    {
        return substr('P'.$idProceso, 0, 12);
    }

    /** @return int documentos nuevos */
    private function guardarDocumentos(int $actuacionId, array $docs, array $urls): int
    {
        $nuevos = 0;
        foreach ($docs as $d) {
            $doc = Documento::firstOrCreate(['cpnu_id_reg_documento' => $d->idRegDocumento], [
                'actuacion_id' => $actuacionId,
                'nombre' => TextoFuente::corto($d->nombre),
                'descripcion' => TextoFuente::corto($d->descripcion),
                'tipo' => TextoFuente::corto($d->tipo),
                'fecha_carga' => $d->fechaCarga,
                'url_descarga' => $urls[$d->idRegDocumento] ?? null,
            ]);
            if ($doc->wasRecentlyCreated) {
                $nuevos++;
            }
        }

        return $nuevos;
    }

    /**
     * casos.solo_portal: true si algún radicado seguido no tiene procesos en CPNU ni instancia;
     * false si CPNU respondió para todos sin falla; si hubo fallas de búsqueda, no se cambia.
     */
    private function actualizarSoloPortal(Caso $caso, ResultadoRecoleccion $r): void
    {
        $sinInstancia = array_filter($r->soloPortal, fn (string $rad) => ! Instancia::where('caso_id', $caso->id)->where('radicado', $rad)->exists());

        if ($sinInstancia !== []) {
            $valor = true;
        } elseif (! $r->tieneErrores('cpnu')) {
            $valor = false;
        } else {
            return;
        }

        if ($caso->solo_portal !== $valor) {
            $caso->forceFill(['solo_portal' => $valor])->save();
        }
    }

    /** El radicado de la instancia: la llave del proceso si es del mismo caso; si no, el buscado. */
    private function radicadoDeProceso(ProcesoCpnu $p, string $buscado, Caso $caso): string
    {
        $llave = preg_replace('/\D/', '', $p->llaveProceso) ?? '';

        return strlen($llave) === 23 && str_starts_with($llave, $caso->radicado_base) ? $llave : $buscado;
    }

    /** Sin tildes, espacios colapsados, mayúsculas (spec 6.3). */
    public static function nombreNormalizado(string $nombre): string
    {
        return TextoFuente::nombreNormalizado($nombre);
    }

    // ------------------------------------------------------------------ portal (ReconciliadorPortal)

    /**
     * Instancia del caso a la que pertenece una publicación, o null si no hay certeza (ver
     * ReconciliadorPortal::asignarInstancia()).
     *
     * @param  Collection<int, Instancia>  $instancias
     */
    public function asignarInstancia(string $texto, Collection $instancias): ?Instancia
    {
        return $this->portal->asignarInstancia($texto, $instancias);
    }

    // ------------------------------------------------------------------ fijación (RecalculadorFijacion)

    /** Clave de lote de una publicación para la regla de fijación (ver RecalculadorFijacion::lote()). */
    public static function lote(Publicacion $p): ?string
    {
        return RecalculadorFijacion::lote($p);
    }

    /** Minúsculas, sin tildes, sin extensión, espacios y guiones bajos colapsados. */
    public static function nombreArchivo(string $nombre): string
    {
        return TextoFuente::nombreArchivo($nombre);
    }
}
