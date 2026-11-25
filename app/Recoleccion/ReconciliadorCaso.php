<?php

namespace App\Recoleccion;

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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Recolección de UN caso (spec 6.4): CPNU, portal y luego regla de fijación (6.5).
 *
 * - Primero se consulta la fuente (sin transacción abierta) y luego se escribe en una
 *   transacción por fuente y por radicado: una falla de CPNU no deshace lo del portal.
 * - Idempotente: las filas se identifican por los ids de la fuente; correr dos veces seguidas
 *   no crea ni emite nada.
 * - Los eventos se emiten al final, después de confirmar las transacciones, y solo por filas
 *   nuevas (más ActuacionActualizada cuando cambia la fecha de fijación de una ya conocida).
 */
class ReconciliadorCaso
{
    public const FUENTES = ['cpnu', 'portal'];

    /** @var list<object> eventos confirmados, pendientes de emitir */
    private array $eventos = [];

    /** @var array<int, true> ids de actuaciones creadas en esta corrida */
    private array $actuacionesCreadas = [];

    public function __construct(
        private readonly ParserPortal $parser = new ParserPortal,
        private readonly CalculadoraFijacion $calculadora = new CalculadoraFijacion,
    ) {}

    /**
     * @param  list<string>  $fuentes  subconjunto de ['cpnu', 'portal'] (para saltar una fuente caída)
     */
    public function recolectar(Caso $caso, ClienteCpnu $cpnu, ClientePortal $portal, array $fuentes = self::FUENTES): ResultadoRecoleccion
    {
        $this->eventos = [];
        $this->actuacionesCreadas = [];
        $r = new ResultadoRecoleccion;
        $radicados = $this->radicadosSeguidos($caso);

        if (in_array('cpnu', $fuentes, true)) {
            $this->conRevision($caso, 'cpnu', $r, function () use ($caso, $cpnu, $radicados, $r) {
                foreach ($radicados as $radicado) {
                    $this->cpnuRadicado($caso, $radicado, $cpnu, $r);
                }
            });
        }

        if (in_array('portal', $fuentes, true)) {
            $this->conRevision($caso, 'portal', $r, function () use ($caso, $portal, $radicados, $r) {
                foreach ($radicados as $radicado) {
                    $this->portalRadicado($caso, $radicado, $portal, $r);
                }
            });
        }

        $this->recalcularFijacion($caso);

        $eventos = $this->eventos;
        $this->eventos = [];
        // Si quien llama tiene una transacción abierta, se espera a que la confirme.
        DB::afterCommit(function () use ($eventos) {
            foreach ($eventos as $e) {
                event($e);
            }
        });

        return $r;
    }

    /** @return list<string> radicados completos seguidos por seguimientos activos del caso */
    public function radicadosSeguidos(Caso $caso): array
    {
        $hoy = now(config('app.display_timezone'))->toDateString();
        $seguimientos = Seguimiento::sinAislamiento()
            ->where('caso_id', $caso->id)
            ->whereDate('activo_desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('activo_hasta')->orWhereDate('activo_hasta', '>=', $hoy))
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

    // ------------------------------------------------------------------ revisiones

    private function conRevision(Caso $caso, string $fuente, ResultadoRecoleccion $r, callable $trabajo): void
    {
        $inicio = now();
        $t0 = hrtime(true);
        $antes = $r->totalNuevos();
        $erroresAntes = count($r->errores[$fuente] ?? []);
        $avisosAntes = count($r->avisos[$fuente] ?? []);

        $trabajo();

        $errores = array_slice($r->errores[$fuente] ?? [], $erroresAntes);
        $avisos = array_slice($r->avisos[$fuente] ?? [], $avisosAntes);

        if ($errores !== []) {
            $resultado = 'error';
            $tipo = $errores[0]['tipo'];
            $mensajes = array_merge(array_column($errores, 'mensaje'), $avisos);
        } else {
            $resultado = $r->totalNuevos() > $antes ? 'ok' : 'sin_cambios';
            $tipo = $avisos !== [] ? 'aviso' : null;
            $mensajes = $avisos;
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

    // ------------------------------------------------------------------ CPNU

    private function cpnuRadicado(Caso $caso, string $radicado, ClienteCpnu $cpnu, ResultadoRecoleccion $r): void
    {
        try {
            $procesos = $cpnu->buscarPorRadicado($radicado);
        } catch (ErrorFuente $e) {
            $r->error('cpnu', $e->tipo, "{$radicado}: {$e->getMessage()}");

            return;
        }

        if ($procesos === []) {
            $r->soloPortal[] = $radicado;
            DB::transaction(function () use ($caso, $radicado) {
                Instancia::where('caso_id', $caso->id)->where('radicado', $radicado)->where('solo_portal', false)
                    ->get()->each(fn (Instancia $i) => $i->update(['solo_portal' => true]));
            });

            return;
        }

        // 1. Consultar la fuente (sin transacción abierta).
        $planes = [];
        foreach ($procesos as $p) {
            try {
                $planes[] = $this->planProceso($p, $cpnu, $r);
            } catch (ErrorFuente $e) {
                $r->error('cpnu', $e->tipo, "{$radicado} proceso {$p->idProceso}: {$e->getMessage()}");
            }
        }

        // 2. Escribir todo lo del radicado en una transacción.
        $pendientes = [];
        DB::transaction(function () use ($caso, $radicado, $planes, $r, &$pendientes) {
            $pendientes = [];
            foreach ($planes as $plan) {
                $this->aplicarPlan($caso, $radicado, $plan, $r, $pendientes);
            }
        });
        array_push($this->eventos, ...$pendientes);
    }

    /**
     * Lo que hay que pedir a CPNU para un proceso, ya pedido.
     *
     * @return array{proceso: ProcesoCpnu, instancia: ?Instancia, detalle: ?DetalleCpnu, sujetos: ?array, actuaciones: ?array, documentos: array<int, array>}
     */
    private function planProceso(ProcesoCpnu $p, ClienteCpnu $cpnu, ResultadoRecoleccion $r): array
    {
        $instancia = Instancia::where('cpnu_id_proceso', (string) $p->idProceso)->first();
        $haceUnDia = now()->subDay();
        $plan = ['proceso' => $p, 'instancia' => $instancia, 'detalle' => null, 'sujetos' => null, 'actuaciones' => null, 'documentos' => [], 'urls' => []];

        $refrescarDetalle = $instancia === null
            || $instancia->detalle_revisado_at === null
            || $instancia->detalle_revisado_at->lt($haceUnDia);

        if ($refrescarDetalle) {
            $plan['detalle'] = $cpnu->detalle($p->idProceso);
            if ($instancia === null && trim((string) $plan['detalle']->codDespachoCompleto) === '') {
                throw new ErrorFuente(ErrorFuente::FORMATO, 'Detalle sin codDespachoCompleto; no se crea la instancia (identidad = radicado + despacho).');
            }
        }

        if ($p->esPrivado) {
            return $plan;
        }

        if ($refrescarDetalle) {
            $plan['sujetos'] = $cpnu->sujetos($p->idProceso);
        }

        $pedirActuaciones = $instancia === null
            || $instancia->ultima_actuacion_fecha?->format('Y-m-d') !== $p->fechaUltimaActuacion
            || $instancia->ultima_revision_at === null
            || $instancia->ultima_revision_at->lt($haceUnDia);

        if (! $pedirActuaciones) {
            return $plan;
        }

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
            try {
                $plan['documentos'][$a->idRegActuacion] = $cpnu->documentosActuacion($a->idRegActuacion);
            } catch (ErrorFuente $e) {
                $r->error('cpnu', $e->tipo, "Documentos de la actuación {$a->idRegActuacion}: {$e->getMessage()}");
            }
        }
        foreach ($plan['documentos'] as $idAct => $docs) {
            foreach ($docs as $d) {
                $plan['urls'][$d->idRegDocumento] = $cpnu->urlDescarga($d->idRegDocumento);
            }
        }

        return $plan;
    }

    /** @param  list<object>  $pendientes */
    private function aplicarPlan(Caso $caso, string $radicado, array $plan, ResultadoRecoleccion $r, array &$pendientes): void
    {
        /** @var ProcesoCpnu $p */
        $p = $plan['proceso'];
        $detalle = $plan['detalle'];
        $instancia = $plan['instancia'];

        if ($instancia === null) {
            $radInst = $this->radicadoDeProceso($p, $radicado, $caso);
            $cod = trim((string) $detalle->codDespachoCompleto);
            // Una instancia con la misma identidad (radicado + despacho) sin id de CPNU se adopta.
            $instancia = Instancia::where('radicado', $radInst)->where('cod_despacho', $cod)->first()
                ?? new Instancia(['caso_id' => $caso->id, 'radicado' => $radInst, 'cod_despacho' => $cod]);
        }

        $instancia->fill([
            'cpnu_id_proceso' => (string) $p->idProceso,
            'cpnu_id_conexion' => $p->idConexion === null ? null : (string) $p->idConexion,
            'es_privado' => $p->esPrivado,
            'solo_portal' => false,
            'departamento' => $p->departamento ?? $instancia->departamento,
            'despacho_nombre' => $instancia->despacho_nombre ?? ($p->despacho !== '' ? $p->despacho : null),
            'fecha_proceso' => $instancia->fecha_proceso ?? $p->fechaProceso,
        ]);

        if ($detalle !== null) {
            $instancia->fill([
                'despacho_nombre' => $detalle->despacho ?? $instancia->despacho_nombre,
                'ponente' => $detalle->ponente,
                'tipo_proceso' => $detalle->tipoProceso,
                'clase_proceso' => $detalle->claseProceso,
                'subclase_proceso' => $detalle->subclaseProceso,
                'fecha_proceso' => $detalle->fechaProceso ?? $instancia->fecha_proceso,
                'fuente_ultima_actualizacion' => $detalle->ultimaActualizacion,
                'detalle_revisado_at' => now(),
            ]);
            if (trim((string) $detalle->codDespachoCompleto) !== '' && $instancia->exists
                && $instancia->cod_despacho !== trim((string) $detalle->codDespachoCompleto)) {
                $r->aviso('cpnu', "Proceso {$p->idProceso}: CPNU informa otro despacho ({$detalle->codDespachoCompleto}); se conserva {$instancia->cod_despacho}.");
            }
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
            $pendientes[] = new InstanciaNueva($instancia->id);
        }

        foreach ($plan['sujetos'] ?? [] as $s) {
            $sujeto = Sujeto::firstOrNew(['cpnu_id_reg_sujeto' => $s->idRegSujeto]);
            $sujeto->fill([
                'instancia_id' => $instancia->id,
                'tipo_sujeto' => $s->tipoSujeto !== '' ? $s->tipoSujeto : null,
                'nombre' => $s->nombreRazonSocial,
                'nombre_normalizado' => self::nombreNormalizado($s->nombreRazonSocial),
                'es_emplazado' => $s->esEmplazado,
                'identificacion_fuente' => $s->identificacion,
            ]);
            if ($sujeto->isDirty()) {
                $sujeto->save();
            }
        }

        foreach ($plan['actuaciones'] ?? [] as $a) {
            $act = Actuacion::firstOrCreate(['cpnu_id_reg_actuacion' => $a->idRegActuacion], [
                'instancia_id' => $instancia->id,
                'cons_actuacion' => $a->consActuacion,
                'fecha_actuacion' => $a->fechaActuacion,
                'nombre' => $a->actuacion,
                'anotacion' => $a->anotacion,
                'fecha_inicial' => $a->fechaInicial,
                'fecha_final' => $a->fechaFinal,
                'fecha_registro' => $a->fechaRegistro,
                'con_documentos' => $a->conDocumentos,
                'es_fijacion_estado' => VinculadorPublicaciones::normalizar($a->actuacion) === 'fijacion estado',
                'vista_primera_vez_at' => now(),
            ]);
            if (! $act->wasRecentlyCreated) {
                continue;
            }
            $r->nuevasActuaciones++;
            $this->actuacionesCreadas[$act->id] = true;
            $pendientes[] = new ActuacionNueva($act->id);

            foreach ($plan['documentos'][$a->idRegActuacion] ?? [] as $d) {
                $doc = Documento::firstOrCreate(['cpnu_id_reg_documento' => $d->idRegDocumento], [
                    'actuacion_id' => $act->id,
                    'nombre' => $d->nombre,
                    'descripcion' => $d->descripcion,
                    'tipo' => $d->tipo,
                    'fecha_carga' => $d->fechaCarga,
                    'url_descarga' => $plan['urls'][$d->idRegDocumento] ?? null,
                ]);
                if ($doc->wasRecentlyCreated) {
                    $r->nuevosDocumentos++;
                }
            }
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

    private function portalRadicado(Caso $caso, string $radicado, ClientePortal $portal, ResultadoRecoleccion $r): void
    {
        try {
            $resultados = $portal->buscar($radicado);
        } catch (ErrorFuente $e) {
            $r->error('portal', $e->tipo, "{$radicado}: {$e->getMessage()}");

            return;
        }

        $ids = array_map(fn (ResultadoPortal $x) => $x->fileEntryId, $resultados);
        $existentes = Publicacion::whereIn('portal_file_entry_id', $ids)->get()->keyBy(fn ($p) => (int) $p->portal_file_entry_id);

        // 1. Consultar la fuente: enlace al PDF de los nuevos (y reintento de los que quedaron sin él).
        $nuevos = [];
        $pdfs = [];
        $reintentos = [];
        foreach ($resultados as $res) {
            $existente = $existentes->get($res->fileEntryId);
            if ($existente !== null) {
                if ($existente->url_pdf === null && (int) $existente->caso_id === $caso->id) {
                    try {
                        if (($url = $portal->urlPdf($res)) !== null) {
                            $reintentos[$existente->id] = $url;
                        }
                    } catch (ErrorFuente) {
                        // Se volverá a intentar en la próxima corrida.
                    }
                }

                continue;
            }
            if (isset($nuevos[$res->fileEntryId])) {
                continue;
            }
            $nuevos[$res->fileEntryId] = $res;
            try {
                $pdfs[$res->fileEntryId] = $portal->urlPdf($res);
            } catch (ErrorFuente $e) {
                $pdfs[$res->fileEntryId] = null;
                $r->error('portal', $e->tipo, "PDF de la publicación {$res->fileEntryId}: {$e->getMessage()}");
            }
        }

        if ($nuevos === [] && $reintentos === []) {
            return;
        }

        // 2. Escribir.
        $instancias = Instancia::where('caso_id', $caso->id)->get();
        $pendientes = [];
        DB::transaction(function () use ($caso, $radicado, $nuevos, $pdfs, $reintentos, $instancias, $r, &$pendientes) {
            $pendientes = [];
            foreach ($reintentos as $id => $url) {
                Publicacion::whereKey($id)->update(['url_pdf' => $url]);
            }
            foreach ($nuevos as $res) {
                $tipo = $this->parser->clasificar($res->titulo, $res->extracto, $radicado);
                $instancia = $this->asignarInstancia($res->titulo.' '.$res->extracto, $instancias);

                $pub = Publicacion::firstOrCreate(['portal_file_entry_id' => $res->fileEntryId], [
                    'caso_id' => $caso->id,
                    'instancia_id' => $instancia?->id,
                    'titulo' => Str::limit($res->titulo, 255, ''),
                    'tipo' => $tipo,
                    'numero_estado' => $tipo === 'estado' ? $this->parser->numeroEstado($res->titulo) : null,
                    'fecha_fijacion' => $tipo === 'estado' ? $this->parser->fechaFijacionDeEstado($res->titulo) : null,
                    'subida_at' => $res->subidaAt === null ? null : Carbon::instance($res->subidaAt)->utc(),
                    'subida_por' => $res->subidaPor,
                    'url_vista' => $res->urlVista,
                    'url_pdf' => $pdfs[$res->fileEntryId] ?? null,
                    'extracto' => $res->extracto,
                    'asignacion' => $instancia === null ? 'por_revisar' : 'automatica',
                    'vista_primera_vez_at' => now(),
                ]);
                if ($pub->wasRecentlyCreated) {
                    $r->nuevasPublicaciones++;
                    $pendientes[] = new PublicacionNueva($pub->id);
                }
            }
        });
        array_push($this->eventos, ...$pendientes);
    }

    /**
     * Instancia del caso a la que pertenece una publicación, o null si no hay certeza.
     *
     * Se buscan en el título/extracto los radicados de las instancias del caso, completos
     * (admitiendo separadores entre dígitos) o en forma corta AAAA-NNNNN-TT. Debe aparecer
     * exactamente un radicado; si ese radicado tiene varias instancias (varios despachos),
     * decide el nombre del despacho judicial. Nunca se adivina.
     *
     * @param  Collection<int, Instancia>  $instancias
     */
    public function asignarInstancia(string $texto, Collection $instancias): ?Instancia
    {
        $colapsado = (string) preg_replace('/(?<=\d)[\s.\-]+(?=\d)/u', '', $texto);
        $mencionados = [];
        foreach ($instancias->pluck('radicado')->unique() as $rad) {
            $r = Radicado::desdeTexto($rad);
            $corto = '/(?<!\d)'.$r->anio().'\s*-\s*'.substr($rad, 16, 5).'\s*-\s*'.$r->terminacion().'(?!\d)/u';
            if (preg_match('/(?<!\d)'.$rad.'(?!\d)/', $colapsado) || preg_match($corto, $texto)) {
                $mencionados[] = $rad;
            }
        }
        if (count($mencionados) !== 1) {
            return null;
        }

        $candidatas = $instancias->where('radicado', $mencionados[0])->values();
        if ($candidatas->count() === 1) {
            return $candidatas->first();
        }

        $normal = ' '.VinculadorPublicaciones::normalizar($texto).' ';
        $porDespacho = $candidatas->filter(fn (Instancia $i) => $i->despacho_nombre !== null
            && str_contains($normal, ' '.VinculadorPublicaciones::normalizar($i->despacho_nombre).' '))->values();

        return $porDespacho->count() === 1 ? $porDespacho->first() : null;
    }

    // ------------------------------------------------------------------ fijación

    private function recalcularFijacion(Caso $caso): void
    {
        foreach (Instancia::where('caso_id', $caso->id)->orderBy('id')->get() as $instancia) {
            $this->recalcularInstancia($instancia);
        }
    }

    private function recalcularInstancia(Instancia $instancia): void
    {
        $actuaciones = Actuacion::where('instancia_id', $instancia->id)->with('documentos')->orderBy('id')->get();
        $publicaciones = Publicacion::where('instancia_id', $instancia->id)->orderBy('id')->get();
        if ($actuaciones->isEmpty() && $publicaciones->isEmpty()) {
            return;
        }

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
            $publicaciones->map(fn (Publicacion $p) => new PublicacionDatos(
                $p->id,
                $p->tipo,
                $p->titulo,
                $p->extracto,
                $p->subida_at?->copy()->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i'),
                $p->tipo === PublicacionDatos::ESTADO ? $p->fecha_fijacion?->format('Y-m-d') : null,
                $p->numero_estado,
            ))->all(),
            $documentosCpnu,
        );

        $pendientes = [];
        DB::transaction(function () use ($actuaciones, $publicaciones, $calculo, $documentosCpnu, &$pendientes) {
            $pendientes = [];
            foreach ($actuaciones as $a) {
                $res = $calculo->resultados[$a->id] ?? null;
                if ($res === null) {
                    continue;
                }
                $anterior = $a->fecha_fijacion?->format('Y-m-d');
                $a->fill([
                    'fecha_fijacion' => $res->fecha,
                    'fecha_fijacion_origen' => $res->origen,
                    'fecha_fijacion_ambigua' => $res->ambigua,
                    'termino_inicio' => $res->terminoInicial,
                    'termino_fin' => $res->terminoFinal,
                    'numero_estado' => $res->numeroEstado,
                ]);
                $esNueva = isset($this->actuacionesCreadas[$a->id]);
                if ($res->fecha !== $anterior && ! $esNueva) {
                    $a->actualizada_at = now();
                }
                if (! $a->isDirty()) {
                    continue;
                }
                $a->save();
                if ($res->fecha !== null && $res->fecha !== $anterior && ! $esNueva) {
                    $pendientes[] = new ActuacionActualizada($a->id, $anterior, $res->fecha);
                }
            }

            foreach ($publicaciones as $p) {
                if (! array_key_exists($p->id, $calculo->fechasPublicaciones)) {
                    continue;
                }
                $p->fecha_fijacion = $calculo->fechasPublicaciones[$p->id];
                if ($p->isDirty('fecha_fijacion')) {
                    $p->save();
                }
            }

            $this->sincronizarVinculos($actuaciones->pluck('id')->all(), $calculo->vinculos, $documentosCpnu);
        });
        array_push($this->eventos, ...$pendientes);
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
