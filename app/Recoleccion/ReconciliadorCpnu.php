<?php

namespace App\Recoleccion;

use App\Dominio\Fijacion\VinculadorPublicaciones;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
use App\Models\Instancia;
use App\Models\Sujeto;
use Illuminate\Support\Facades\DB;

/**
 * Recolección de CPNU para un caso (spec 6.4): instancias (incluidos los procesos privados),
 * sujetos, actuaciones y documentos, y casos.solo_portal. Consulta primero (ConsultaCpnu) y
 * escribe después, en una transacción por radicado con bandeja de salida.
 */
final class ReconciliadorCpnu
{
    /** @var array<int, true> ids de actuaciones creadas en la corrida en curso */
    private array $actuacionesCreadas = [];

    public function __construct(
        private readonly BandejaSalida $bandeja,
        private readonly ConsultaCpnu $consulta = new ConsultaCpnu,
        private readonly IdentidadInstancia $identidad = new IdentidadInstancia,
        private readonly EnriquecedorCatalogo $catalogo = new EnriquecedorCatalogo,
    ) {}

    /** Al empezar la recolección de un caso. */
    public function reiniciar(): void
    {
        $this->actuacionesCreadas = [];
    }

    /** @return array<int, true> ids de actuaciones creadas desde reiniciar() */
    public function actuacionesCreadas(): array
    {
        return $this->actuacionesCreadas;
    }

    /**
     * CPNU respondió 403/429: cuenta como falla de la fuente (error 'limitado') y empieza el
     * enfriamiento (LimiteCpnu): ni esta corrida ni las siguientes le piden nada hasta que venza.
     */
    public static function limitado(ResultadoRecoleccion $r, string $contexto, ErrorFuente $e): void
    {
        LimiteCpnu::activar();
        $r->error('cpnu', ErrorFuente::LIMITADO, "{$contexto}: {$e->getMessage()}");
    }

    /**
     * Un radicado: búsqueda, plan por proceso (ConsultaCpnu) y escritura en una transacción.
     *
     * $ligera (revisión diaria, Task 11): tras la búsqueda (la única petición), si los procesos, su
     * fechaUltimaActuacion y la marca de privado son los guardados (sinCambios()), no se pide nada
     * más (y ultima_revision_at queda al día), salvo a las instancias con refresco semanal pendiente
     * (plan completo) o con actuación de los últimos 3 días (solo actuaciones incrementales). Si algo
     * cambió, sigue el camino completo de siempre (refresco semanal incluido).
     *
     * $forzarActuaciones (prioritaria): pide las actuaciones nuevas aunque la fecha no cambie y la
     * revisión ligera haya dejado ultima_revision_at al día (el caso apareció en un estado).
     *
     * $revisarPagina (lote nocturno, RevisionTardias): en la revisión ligera, las instancias de turno
     * leen su página de actuaciones aunque nada haya cambiado, para ver las registradas tarde con
     * fecha vieja (no cambian fechaUltimaActuacion).
     */
    public function radicado(Caso $caso, string $radicado, ClienteCpnu $cpnu, ResultadoRecoleccion $r, bool $ligera = false, bool $forzarActuaciones = false, bool $revisarPagina = false): void
    {
        try {
            $procesos = $cpnu->buscarPorRadicado($radicado);
        } catch (ErrorFuente $e) {
            $e->tipo === ErrorFuente::LIMITADO
                ? self::limitado($r, $radicado, $e)
                : $r->error('cpnu', $e->tipo, "{$radicado}: {$e->getMessage()}");
            if ($e->esFallaDeFuente()) {
                $r->fuentesConFalla['cpnu'] = true;
            }

            return;
        }

        $this->consulta->reiniciarCupo();

        if ($procesos === []) {
            $r->soloPortal[] = $radicado;
            $this->bandeja->transaccion(function () use ($caso, $radicado) {
                Instancia::where('caso_id', $caso->id)->where('radicado', $radicado)->where('solo_portal', false)
                    ->get()->each(fn (Instancia $i) => $i->update(['solo_portal' => true]));
            });

            return;
        }

        /** @var array<string, true> $refrescar idProceso con refresco semanal pendiente */
        $refrescar = [];
        /** @var array<string, true> $soloActuaciones idProceso con actuación reciente o con documento pendiente: actuaciones incrementales */
        $soloActuaciones = [];
        /** @var array<string, true> $paginaDeTurno idProceso cuya página de actuaciones lee el lote nocturno (RevisionTardias) */
        $paginaDeTurno = [];
        if ($ligera) {
            $guardadas = Instancia::whereIn('cpnu_id_proceso', array_map(fn (ProcesoCpnu $p) => (string) $p->idProceso, $procesos))
                ->where('es_privado', false)->get();
            foreach ($guardadas as $i) {
                if ($revisarPagina && RevisionTardias::toca($i)) {
                    $paginaDeTurno[(string) $i->cpnu_id_proceso] = true;
                }
                if (RefrescoSemanal::toca($i)) {
                    $refrescar[(string) $i->cpnu_id_proceso] = true;
                } elseif (ConsultaCpnu::actuacionReciente($i) || ConsultaCpnu::conDocumentoPendiente($i) || isset($paginaDeTurno[(string) $i->cpnu_id_proceso])) {
                    $soloActuaciones[(string) $i->cpnu_id_proceso] = true;
                }
            }
            if ($this->sinCambios($caso, $radicado, $procesos)) {
                // Fecha confirmada sin cambios: cuenta como revisión de las actuaciones (un cambio
                // posterior no vuelve a pedir todo por la regla de 24 h).
                Instancia::whereKey($guardadas->modelKeys())->update(['ultima_revision_at' => now()]);
                // Solo los procesos con refresco semanal o con actuación de los últimos días (un segundo
                // auto con la misma fecha no cambia fechaUltimaActuacion).
                $procesos = array_values(array_filter($procesos, fn (ProcesoCpnu $p) => isset($refrescar[(string) $p->idProceso]) || isset($soloActuaciones[(string) $p->idProceso])));
                if ($procesos === []) {
                    return;
                }
            } else {
                $soloActuaciones = [];
            }
        }

        // 1. Consultar la fuente (sin transacción abierta). Las fallas de un proceso son secundarias.
        $planes = [];
        foreach ($procesos as $p) {
            try {
                // Si algo cambió (camino completo), la instancia de turno igual lee su página.
                $planes[] = $this->consulta->planProceso($p, $cpnu, $r, isset($refrescar[(string) $p->idProceso]), isset($soloActuaciones[(string) $p->idProceso]), $forzarActuaciones || isset($paginaDeTurno[(string) $p->idProceso]));
            } catch (ErrorFuente $e) {
                if ($e->tipo === ErrorFuente::LIMITADO) {
                    // Se guarda lo ya consultado y no se le pide nada más a CPNU.
                    self::limitado($r, "{$radicado} proceso {$p->idProceso}", $e);
                    break;
                }
                $r->secundario('cpnu', $e->tipo, "{$radicado} proceso {$p->idProceso}: {$e->getMessage()}");
            }
        }

        // 2. Escribir todo lo del radicado en una transacción.
        $this->bandeja->transaccion(function () use ($caso, $radicado, $planes, $r) {
            $antes = $r->nuevasInstancias + $r->nuevasActuaciones;
            foreach ($planes as $plan) {
                $this->aplicarPlan($caso, $radicado, $plan, $r);
            }
            // Instancia o actuación nueva: casos.ultima_novedad_at, en la misma transacción.
            if ($r->nuevasInstancias + $r->nuevasActuaciones > $antes) {
                $caso->marcarNovedad(now());
            }
        });
    }

    /**
     * ¿Lo que CPNU devolvió para el radicado es lo guardado? Mismos procesos (ni nuevos ni quitados),
     * cada uno con instancia de este caso, no solo_portal, la misma marca de privado y, si no es
     * privado, la misma fechaUltimaActuacion. Una instancia que la búsqueda no marca privada pero
     * que quedó privada porque CPNU negó su detalle cuenta igual si ese detalle se intentó en las
     * últimas 24 h (el reintento de siempre, una vez al día).
     *
     * @param  list<ProcesoCpnu>  $procesos
     */
    private function sinCambios(Caso $caso, string $radicado, array $procesos): bool
    {
        $ids = array_map(fn (ProcesoCpnu $p) => (string) $p->idProceso, $procesos);
        if (count(array_unique($ids)) !== count($ids)) {
            return false;
        }
        $guardadas = Instancia::whereIn('cpnu_id_proceso', $ids)->get()->keyBy(fn (Instancia $i) => (string) $i->cpnu_id_proceso);
        foreach ($procesos as $p) {
            $i = $guardadas->get((string) $p->idProceso);
            if ($i === null || (int) $i->caso_id !== (int) $caso->id || $i->solo_portal) {
                return false;
            }
            if ($i->es_privado !== $p->esPrivado) {
                $negadoReciente = $i->es_privado && $i->detalle_revisado_at !== null && $i->detalle_revisado_at->gt(now()->subHours(24));
                if (! $negadoReciente) {
                    return false;
                }

                continue;
            }
            if (! $p->esPrivado && $i->ultima_actuacion_fecha?->format('Y-m-d') !== $p->fechaUltimaActuacion) {
                return false;
            }
        }

        return ! Instancia::where('caso_id', $caso->id)->where('radicado', $radicado)
            ->whereNotNull('cpnu_id_proceso')->whereNotIn('cpnu_id_proceso', $ids)->exists();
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
                    if ($this->identidad->ocupante($radInst, $cod) !== null) {
                        $cod = IdentidadInstancia::codigoProvisional($p->idProceso);
                    }
                } elseif (! $this->identidad->liberarCodigo($radInst, $cod, null, $r)) {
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
                $this->identidad->confirmarCodDespacho($instancia, $cod, $p, $r);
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
            // Primera carga (todas las actuaciones) o refresco semanal: cuenta como refresco completo.
            if (($plan['completo'] ?? false) || $plan['instancia'] === null) {
                $instancia->refresco_completo_at = now();
            }
        }

        $nueva = ! $instancia->exists;
        if ($instancia->isDirty()) {
            $instancia->save();
        }
        // Código real nuevo para el catálogo de despachos (una consulta por código y corrida).
        $this->catalogo->desdeInstancia($instancia);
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
                'nombre_normalizado' => TextoFuente::nombreNormalizado($s->nombreRazonSocial),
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

        // CPNU adjuntó después el documento de una actuación ya guardada sin él (ConsultaCpnu).
        if (($plan['con_documentos'] ?? []) !== []) {
            Actuacion::whereKey(array_keys($plan['con_documentos']))->update(['con_documentos' => true]);
        }
        foreach ($plan['reintentos'] as $actuacionId => $docs) {
            Actuacion::whereKey($actuacionId)->update([
                'documentos_revisados_at' => now(),
                'documentos_intentos' => DB::raw('documentos_intentos + 1'),
            ]);
            $r->nuevosDocumentos += $this->guardarDocumentos($actuacionId, $docs ?? [], $plan['urls']);
        }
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
    public function actualizarSoloPortal(Caso $caso, ResultadoRecoleccion $r): void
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
}
