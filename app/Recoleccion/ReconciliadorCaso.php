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

    /** @var list<int> ids de novedades_pendientes de la transacción en curso */
    private array $lote = [];

    /** @var array<int, true> ids de actuaciones creadas en esta corrida */
    private array $actuacionesCreadas = [];

    /** Consultas de documentos de CPNU que aún se pueden hacer para el radicado en curso. */
    private int $cupoDocumentos = 0;

    /** Vistas del portal (url del PDF) que aún se pueden pedir para el radicado en curso. */
    private int $cupoVistas = 0;

    public function __construct(
        private readonly DespachadorNovedades $despachador,
        private readonly ParserPortal $parser = new ParserPortal,
        private readonly CalculadoraFijacion $calculadora = new CalculadoraFijacion,
    ) {}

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
                    $this->protegido($r, 'cpnu', 'reasignación', fn () => $this->reasignarPorRevisar($caso, $r));
                }
            });
        }

        if (in_array('portal', $fuentes, true)) {
            // Primera corrida del portal para el caso: ninguna revisión anterior sin error.
            $cargaInicial = ! Revision::where('caso_id', $caso->id)->where('fuente', 'portal')->where('resultado', '!=', 'error')->exists();
            $this->conRevision($caso, 'portal', $r, function () use ($caso, $portal, $radicados, $r, $cargaInicial) {
                foreach ($radicados as $radicado) {
                    $this->protegido($r, 'portal', $radicado, fn () => $this->portalRadicado($caso, $radicado, $portal, $r, $cargaInicial));
                }
            });
        }

        $this->recalcularSiHaceFalta($caso, $r);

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

    /**
     * Transacción con bandeja de salida: las novedades encoladas dentro se despachan cuando se
     * confirma (si quien llama tiene una transacción abierta, cuando confirme la suya).
     */
    private function transaccion(callable $trabajo): void
    {
        $this->lote = [];
        try {
            DB::transaction(function () use ($trabajo) {
                $this->lote = [];
                $trabajo();
            });
        } catch (Throwable $e) {
            $this->lote = [];
            throw $e;
        }
        $ids = $this->lote;
        $this->lote = [];
        if ($ids !== []) {
            DB::afterCommit(fn () => $this->despachador->despacharIds($ids));
        }
    }

    private function encolar(object $evento): void
    {
        $this->lote[] = DespachadorNovedades::encolar($evento);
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

    /** Recorta un texto de la fuente al largo de su columna. */
    private static function corto(?string $valor, int $largo = 255): ?string
    {
        return $valor === null ? null : Str::limit($valor, $largo, '');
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
            $this->transaccion(function () use ($caso, $radicado) {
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
        $this->transaccion(function () use ($caso, $radicado, $planes, $r) {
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
            'departamento' => self::corto($p->departamento) ?? $instancia->departamento,
            'despacho_nombre' => $instancia->despacho_nombre ?? self::corto($p->despacho !== '' ? $p->despacho : null),
            'fecha_proceso' => $instancia->fecha_proceso ?? $p->fechaProceso,
        ]);

        if ($detalle !== null) {
            $instancia->fill([
                'despacho_nombre' => self::corto($detalle->despacho) ?? $instancia->despacho_nombre,
                'ponente' => self::corto($detalle->ponente),
                'tipo_proceso' => self::corto($detalle->tipoProceso),
                'clase_proceso' => self::corto($detalle->claseProceso),
                'subclase_proceso' => self::corto($detalle->subclaseProceso),
                'fecha_proceso' => $detalle->fechaProceso ?? $instancia->fecha_proceso,
                'fuente_ultima_actualizacion' => self::corto($detalle->ultimaActualizacion),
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
            $this->encolar(new InstanciaNueva($instancia->id));
        }

        foreach ($plan['sujetos'] ?? [] as $s) {
            $sujeto = Sujeto::firstOrNew(['cpnu_id_reg_sujeto' => $s->idRegSujeto]);
            $sujeto->fill([
                'instancia_id' => $instancia->id,
                'tipo_sujeto' => self::corto($s->tipoSujeto !== '' ? $s->tipoSujeto : null),
                'nombre' => self::corto($s->nombreRazonSocial),
                'nombre_normalizado' => self::nombreNormalizado($s->nombreRazonSocial),
                'es_emplazado' => $s->esEmplazado,
                'identificacion_fuente' => self::corto($s->identificacion),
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
                'nombre' => self::corto($a->actuacion),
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
            $this->encolar(new ActuacionNueva($act->id, $esFijacion, $nueva));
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
                'nombre' => self::corto($d->nombre),
                'descripcion' => self::corto($d->descripcion),
                'tipo' => self::corto($d->tipo),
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
        $t = Str::upper(Str::ascii($nombre));
        $t = trim((string) preg_replace('/\s+/', ' ', $t));

        return Str::limit($t, 191, '');
    }

    // ------------------------------------------------------------------ portal

    private function portalRadicado(Caso $caso, string $radicado, ClientePortal $portal, ResultadoRecoleccion $r, bool $cargaInicial = false): void
    {
        try {
            $resultados = $portal->buscar($radicado);
        } catch (ErrorFuente $e) {
            $r->error('portal', $e->tipo, "{$radicado}: {$e->getMessage()}");

            return;
        }

        // Identidad: ResultadoPortal::clave() ("f:{fileEntryId}" documento, "a:{assetEntryId}" contenido web).
        $existentes = $this->publicacionesExistentes($resultados);
        $enCaso = array_flip(DB::table('caso_publicacion')->where('caso_id', $caso->id)
            ->whereIn('publicacion_id', $existentes->pluck('id'))->pluck('publicacion_id')->map(fn ($id) => (int) $id)->all());

        // 1. Consultar la fuente: PDF de las publicaciones nuevas y reintento con espera de las que
        //    quedaron sin él, hasta el tope de vistas por corrida.
        $this->cupoVistas = max(0, (int) config('fuentes.recoleccion.max_vistas_por_corrida', 20));
        $nuevas = [];
        $pdfs = [];
        $diferidas = [];
        $reintentos = [];
        $paraCaso = [];
        foreach ($resultados as $res) {
            $clave = $res->clave();
            $existente = $existentes->get($clave);
            if ($existente === null && ! isset($nuevas[$clave])) {
                $nuevas[$clave] = $res;
                if ($res->esContenidoWeb) {
                    // Sin PDF: nunca se pide la vista (se enlaza url_vista).
                    $pdfs[$clave] = null;
                } elseif ($this->cupoVistas > 0) {
                    $this->cupoVistas--;
                    $pdfs[$clave] = $this->pedirPdf($portal, $res, $r);
                } else {
                    $pdfs[$clave] = null;
                    $diferidas[$clave] = true;
                }
            } elseif ($existente !== null && ! isset($reintentos[$existente->id]) && $this->cupoVistas > 0 && $this->tocaReintentarPdf($existente)) {
                $this->cupoVistas--;
                $reintentos[$existente->id] = $this->pedirPdf($portal, $res, $r);
            }
            if ($existente === null || ! isset($enCaso[$existente->id])) {
                $paraCaso[$clave] = $res;
            }
        }

        if ($paraCaso === [] && $reintentos === []) {
            return;
        }

        // 2. Escribir.
        $instancias = Instancia::where('caso_id', $caso->id)->get();
        $this->transaccion(function () use ($caso, $radicado, $nuevas, $pdfs, $diferidas, $reintentos, $paraCaso, $instancias, $r, $cargaInicial) {
            foreach ($reintentos as $id => $url) {
                Publicacion::whereKey($id)->update(array_filter([
                    'url_pdf' => $url,
                    'url_pdf_intentado_at' => now(),
                    'url_pdf_intentos' => DB::raw('url_pdf_intentos + 1'),
                ], fn ($v) => $v !== null));
            }

            foreach ($paraCaso as $clave => $res) {
                $pub = isset($nuevas[$clave])
                    ? $this->crearPublicacion($res, $radicado, $pdfs[$clave], isset($diferidas[$clave]))
                    : Publicacion::where(...$res->columnaIdentidad())->firstOrFail();

                $instancia = $this->asignarInstancia($res->titulo.' '.$res->extracto, $instancias);
                if ($this->vincularConCaso($pub->id, $caso->id, $instancia)) {
                    $r->nuevasPublicaciones++;
                    $this->encolar(new PublicacionNueva($pub->id, $caso->id, $cargaInicial));
                }
            }
        });
    }

    /**
     * Publicaciones ya guardadas de estos resultados, por ResultadoPortal::clave().
     *
     * @param  list<ResultadoPortal>  $resultados
     * @return Collection<string, Publicacion>
     */
    private function publicacionesExistentes(array $resultados): Collection
    {
        $archivos = [];
        $contenidos = [];
        foreach ($resultados as $res) {
            if ($res->esContenidoWeb) {
                $contenidos[] = $res->assetEntryId;
            } else {
                $archivos[] = $res->fileEntryId;
            }
        }
        $porArchivo = $archivos === [] ? collect() : Publicacion::whereIn('portal_file_entry_id', $archivos)->get()
            ->keyBy(fn (Publicacion $p) => 'f:'.(int) $p->portal_file_entry_id);
        $porContenido = $contenidos === [] ? collect() : Publicacion::whereIn('portal_asset_entry_id', $contenidos)->get()
            ->keyBy(fn (Publicacion $p) => 'a:'.(int) $p->portal_asset_entry_id);

        return $porArchivo->union($porContenido);
    }

    /**
     * Fila de caso_publicacion. Solo se tolera el duplicado (otra corrida concurrente ya la
     * creó); cualquier otro error (llave foránea, largo) se propaga.
     */
    private function vincularConCaso(int $publicacionId, int $casoId, ?Instancia $instancia): bool
    {
        if (DB::table('caso_publicacion')->where('publicacion_id', $publicacionId)->where('caso_id', $casoId)->exists()) {
            return false;
        }
        try {
            DB::table('caso_publicacion')->insert([
                'publicacion_id' => $publicacionId,
                'caso_id' => $casoId,
                'instancia_id' => $instancia?->id,
                'asignacion' => $instancia === null ? 'por_revisar' : 'automatica',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /** Hechos del PDF (globales: no dependen del caso). $diferida: la vista no se pidió por el tope. */
    private function crearPublicacion(ResultadoPortal $res, string $radicado, ?string $urlPdf, bool $diferida = false): Publicacion
    {
        $tipo = $this->parser->clasificar($res->titulo, $res->extracto, $radicado);
        [$columna, $id] = $res->columnaIdentidad();
        // Un contenido web no tiene PDF: no se intenta nunca (intentos en 0 y sin fecha).
        $sinIntento = $diferida || $res->esContenidoWeb;

        return Publicacion::firstOrCreate([$columna => $id], [
            'titulo' => self::corto($res->titulo),
            'tipo' => $tipo,
            'numero_estado' => $tipo === 'estado' ? self::corto($this->parser->numeroEstado($res->titulo)) : null,
            'fecha_fijacion' => $tipo === 'estado' ? $this->parser->fechaFijacionDeEstado($res->titulo) : null,
            'subida_at' => $res->subidaAt === null ? null : Carbon::instance($res->subidaAt)->utc(),
            'subida_por' => self::corto($res->subidaPor),
            'url_vista' => $res->urlVista,
            'url_pdf' => $urlPdf,
            'url_pdf_intentos' => $sinIntento ? 0 : 1,
            'url_pdf_intentado_at' => $sinIntento ? null : now(),
            'extracto' => $res->extracto,
            'vista_primera_vez_at' => now(),
        ]);
    }

    private function tocaReintentarPdf(Publicacion $p): bool
    {
        return $p->url_pdf === null
            && $p->portal_asset_entry_id === null // contenido web: no tiene PDF
            && (int) $p->url_pdf_intentos < self::MAX_INTENTOS_PDF
            && ($p->url_pdf_intentado_at === null || $p->url_pdf_intentado_at->lte(self::hace(self::REINTENTO_HORAS)));
    }

    private function pedirPdf(ClientePortal $portal, ResultadoPortal $res, ResultadoRecoleccion $r): ?string
    {
        try {
            return $portal->urlPdf($res);
        } catch (ErrorFuente $e) {
            $r->secundario('portal', $e->tipo, "PDF de la publicación {$res->clave()}: {$e->getMessage()}");

            return null;
        }
    }

    /** Al aparecer instancias nuevas, se vuelve a intentar asignar lo que quedó por_revisar. */
    private function reasignarPorRevisar(Caso $caso, ResultadoRecoleccion $r): void
    {
        $filas = DB::table('caso_publicacion')
            ->join('publicaciones', 'publicaciones.id', '=', 'caso_publicacion.publicacion_id')
            ->where('caso_publicacion.caso_id', $caso->id)
            ->whereNull('caso_publicacion.instancia_id')
            ->where('caso_publicacion.asignacion', 'por_revisar')
            ->get(['caso_publicacion.id', 'publicaciones.titulo', 'publicaciones.extracto']);
        if ($filas->isEmpty()) {
            return;
        }

        $instancias = Instancia::where('caso_id', $caso->id)->get();
        $this->transaccion(function () use ($filas, $instancias, $r) {
            foreach ($filas as $f) {
                $instancia = $this->asignarInstancia($f->titulo.' '.$f->extracto, $instancias);
                if ($instancia !== null) {
                    DB::table('caso_publicacion')->where('id', $f->id)->update([
                        'instancia_id' => $instancia->id, 'asignacion' => 'automatica', 'updated_at' => now(),
                    ]);
                    $r->reasignadas++;
                }
            }
        });
    }

    /**
     * Instancia del caso a la que pertenece una publicación, o null si no hay certeza (spec 6.4:
     * por despacho judicial). Una instancia es candidata si el título/extracto trae:
     * - su radicado completo (admitiendo separadores entre dígitos) y, si se conoce el nombre de
     *   su despacho, también ese nombre; o
     * - su forma corta AAAA-NNNNN-TT y SIEMPRE el nombre de su despacho.
     * Debe haber exactamente una candidata. Nunca se adivina.
     *
     * @param  Collection<int, Instancia>  $instancias
     */
    public function asignarInstancia(string $texto, Collection $instancias): ?Instancia
    {

        $candidatas = $instancias->filter(function (Instancia $i) use ($texto) {
            $rad = Radicado::desdeTexto($i->radicado);
            // Dígitos con separadores opcionales ("05001-31-03-001-2024-00001-00"), sin unir radicados vecinos.
            $completo = preg_match('/(?<!\d)'.implode('[\s.\-]?', str_split($rad->completo())).'(?!\d)/u', $texto) === 1;
            $corto = preg_match('/(?<!\d)'.$rad->anio().'\s*-\s*'.substr($rad->completo(), 16, 5).'\s*-\s*'.$rad->terminacion().'(?!\d)/u', $texto) === 1;
            if (! $completo && ! $corto) {
                return false;
            }
            if (trim((string) $i->despacho_nombre) !== '') {
                return ComparadorDespachos::coincide($i->despacho_nombre, $texto);
            }

            return $completo;
        });

        return $candidatas->count() === 1 ? $candidatas->first() : null;
    }

    // ------------------------------------------------------------------ fijación

    /** Solo si el caso recibió algo nuevo en esta corrida o el último recálculo tiene > 24 h. */
    private function recalcularSiHaceFalta(Caso $caso, ResultadoRecoleccion $r): void
    {
        $viejo = $caso->fijacion_recalculada_at === null || $caso->fijacion_recalculada_at->lte(self::hace(self::RECALCULO_HORAS));
        if (! $viejo && $r->totalNuevos() === 0 && $r->reasignadas === 0) {
            return;
        }

        $inicio = now();
        $t0 = hrtime(true);
        $completo = true;
        foreach (Instancia::where('caso_id', $caso->id)->orderBy('id')->get() as $instancia) {
            try {
                $this->recalcularInstancia($instancia);
            } catch (Throwable $e) {
                report($e);
                $r->error('fijacion', 'interno', "Instancia {$instancia->id}: ".$e::class.': '.$e->getMessage());
                $completo = false;
            }
        }

        try {
            $this->recalcularFechasPublicaciones($caso);
        } catch (Throwable $e) {
            report($e);
            $r->error('fijacion', 'interno', 'Publicaciones: '.$e::class.': '.$e->getMessage());
            $completo = false;
        }

        if ($completo) {
            $caso->forceFill(['fijacion_recalculada_at' => now()])->save();

            return;
        }

        // Solo se registran los errores (fuente 'fijacion', columna de texto libre). No es una
        // fuente externa: la tarea 7 no debe contarla para la disponibilidad.
        Revision::create([
            'fuente' => 'fijacion',
            'caso_id' => $caso->id,
            'inicio' => $inicio,
            'duracion_ms' => (int) round((hrtime(true) - $t0) / 1e6),
            'resultado' => 'error',
            'error_tipo' => 'interno',
            'error_mensaje' => implode(' | ', array_column($r->errores['fijacion'] ?? [], 'mensaje')),
        ]);
    }

    private function recalcularInstancia(Instancia $instancia): void
    {
        $actuaciones = Actuacion::where('instancia_id', $instancia->id)->with('documentos')->orderBy('id')->get();
        if ($actuaciones->isEmpty()) {
            return;
        }
        $publicaciones = $instancia->publicaciones()->orderBy('publicaciones.id')->get();

        $documentosCpnu = $this->documentosCpnu($actuaciones, $publicaciones);
        $calculo = $this->calculadora->calcular(
            $actuaciones->map(fn (Actuacion $a) => new ActuacionDatos(
                $a->id,
                $a->nombre,
                $a->fecha_actuacion?->format('Y-m-d'),
                $a->fecha_registro?->format('Y-m-d'),
                $a->fecha_inicial?->format('Y-m-d'),
                $a->fecha_final?->format('Y-m-d'),
                (bool) $a->con_documentos,
                $a->documentos->isNotEmpty(),
            ))->all(),
            $this->datosPublicaciones($publicaciones),
            $documentosCpnu,
        );

        $this->transaccion(function () use ($actuaciones, $calculo, $documentosCpnu) {
            foreach ($actuaciones as $a) {
                $res = $calculo->resultados[$a->id] ?? null;
                if ($res === null) {
                    continue;
                }
                $anterior = $a->fecha_fijacion?->format('Y-m-d');
                $esNueva = isset($this->actuacionesCreadas[$a->id]);
                $a->fill([
                    'fecha_fijacion' => $res->fecha,
                    'fecha_fijacion_origen' => $res->origen,
                    'fecha_fijacion_ambigua' => $res->ambigua,
                    'termino_inicio' => $res->terminoInicial,
                    'termino_fin' => $res->terminoFinal,
                    'numero_estado' => self::corto($res->numeroEstado),
                ]);
                if ($res->fecha !== $anterior && ! $esNueva) {
                    $a->actualizada_at = now();
                }
                if (! $a->isDirty()) {
                    continue;
                }
                $a->save();
                if ($res->fecha !== null && $res->fecha !== $anterior && ! $esNueva) {
                    $this->encolar(new ActuacionActualizada($a->id, $anterior, $res->fecha));
                }
            }

            $this->sincronizarVinculos($actuaciones->pluck('id')->all(), $calculo->vinculos, $documentosCpnu);
        });
    }

    /**
     * fecha_fijacion de las publicaciones del caso (asignadas o no, incluidas las de casos
     * solo portal). Es un hecho global del PDF: la providencia hereda la fecha del estado de su
     * lote (mismo minuto y mismo autor, ver lote()), así que se calcula con el lote completo de
     * todo el sistema, no por instancia, para que dos casos nunca escriban valores distintos.
     */
    private function recalcularFechasPublicaciones(Caso $caso): void
    {
        $delCaso = $caso->publicaciones()->get();
        $subidas = $delCaso->pluck('subida_at')->filter()->map(fn ($s) => $s->format('Y-m-d H:i:s'))->unique()->values();
        if ($subidas->isEmpty()) {
            return;
        }
        $lotes = Publicacion::whereIn('subida_at', $subidas)->orderBy('id')->get();
        $fechas = $this->calculadora->calcular([], $this->datosPublicaciones($lotes))->fechasPublicaciones;

        $this->transaccion(function () use ($delCaso, $fechas) {
            foreach ($delCaso as $p) {
                if (! array_key_exists($p->id, $fechas)) {
                    continue;
                }
                $p->fecha_fijacion = $fechas[$p->id];
                if ($p->isDirty('fecha_fijacion')) {
                    $p->save();
                }
            }
        });
    }

    /**
     * Clave de lote para la calculadora (que solo compara igualdad): minuto de subida en Bogotá +
     * autor normalizado. El portal solo da el minuto, así que dos juzgados que suben en el mismo
     * minuto serían un solo lote si no se distingue el autor. Sin autor no hay lote (null): el
     * paso 2 y la herencia de fecha no aplican.
     */
    public static function lote(Publicacion $p): ?string
    {
        $autor = trim((string) preg_replace('/\s+/', ' ', Str::upper(Str::ascii((string) $p->subida_por))));
        if ($p->subida_at === null || $autor === '') {
            return null;
        }

        return $p->subida_at->copy()->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i').'|'.$autor;
    }

    /** @return list<PublicacionDatos> */
    private function datosPublicaciones(Collection $publicaciones): array
    {
        return $publicaciones->map(fn (Publicacion $p) => new PublicacionDatos(
            $p->id,
            $p->tipo,
            $p->titulo,
            $p->extracto,
            self::lote($p),
            // Para estados, la fecha de su nombre: se recalcula del título para no depender de lo guardado.
            $p->tipo === PublicacionDatos::ESTADO ? $this->parser->fechaFijacionDeEstado($p->titulo) : null,
            $p->numero_estado,
        ))->values()->all();
    }

    /**
     * Documento de CPNU ↔ providencia del portal de la misma instancia cuando el nombre del
     * documento coincide con el título del PDF (sin mayúsculas, tildes, extensión ni separadores).
     *
     * @return array<int, int[]>
     */
    private function documentosCpnu(Collection $actuaciones, Collection $publicaciones): array
    {
        $porTitulo = [];
        foreach ($publicaciones as $p) {
            $porTitulo[self::nombreArchivo($p->titulo)][] = $p->id;
        }

        $mapa = [];
        foreach ($actuaciones as $a) {
            foreach ($a->documentos as $d) {
                foreach ($porTitulo[self::nombreArchivo($d->nombre)] ?? [] as $pubId) {
                    $mapa[$a->id][] = $pubId;
                }
            }
            if (isset($mapa[$a->id])) {
                $mapa[$a->id] = array_values(array_unique($mapa[$a->id]));
            }
        }

        return $mapa;
    }

    /** Minúsculas, sin tildes, sin extensión, espacios y guiones bajos colapsados. */
    public static function nombreArchivo(string $nombre): string
    {
        $t = Str::lower(Str::ascii(trim($nombre)));
        $t = (string) preg_replace('/\.[a-z0-9]{1,5}$/', '', $t);
        $t = (string) preg_replace('/[\s_]+/', ' ', $t);

        return trim($t);
    }

    /**
     * Deja en actuacion_publicacion exactamente los vínculos calculados para las actuaciones de
     * la instancia: los del vinculador (alta|por_revisar) y los del documento de CPNU (alta).
     *
     * @param  list<int>  $actuacionIds
     * @param  list<array{0:int,1:int,2:string}>  $vinculos
     * @param  array<int, int[]>  $documentosCpnu
     */
    private function sincronizarVinculos(array $actuacionIds, array $vinculos, array $documentosCpnu): void
    {
        $deseados = [];
        foreach ($vinculos as [$actId, $pubId, $confianza]) {
            $deseados["{$actId}-{$pubId}"] = [$actId, $pubId, $confianza];
        }
        foreach ($documentosCpnu as $actId => $pubIds) {
            foreach ($pubIds as $pubId) {
                $deseados["{$actId}-{$pubId}"] = [$actId, $pubId, 'alta'];
            }
        }

        $actuales = DB::table('actuacion_publicacion')->whereIn('actuacion_id', $actuacionIds)->get();
        foreach ($actuales as $fila) {
            $clave = "{$fila->actuacion_id}-{$fila->publicacion_id}";
            if (! isset($deseados[$clave])) {
                DB::table('actuacion_publicacion')->where('id', $fila->id)->delete();
            } elseif ($fila->confianza !== $deseados[$clave][2]) {
                DB::table('actuacion_publicacion')->where('id', $fila->id)
                    ->update(['confianza' => $deseados[$clave][2], 'updated_at' => now()]);
            }
            unset($deseados[$clave]);
        }

        foreach ($deseados as [$actId, $pubId, $confianza]) {
            DB::table('actuacion_publicacion')->insert([
                'actuacion_id' => $actId,
                'publicacion_id' => $pubId,
                'confianza' => $confianza,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
