<?php

namespace App\Recoleccion;

use App\Dominio\Fijacion\ActuacionDatos;
use App\Dominio\Fijacion\CalculadoraFijacion;
use App\Dominio\Fijacion\PublicacionDatos;
use App\Dominio\Fijacion\ResultadoFijacion;
use App\Dominio\Fijacion\VinculadorPublicaciones;
use App\Events\ActuacionActualizada;
use App\Fuentes\Portal\ParserPortal;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Revision;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Regla de fijación (spec 6.5) de un caso, tras la recolección: fecha de fijación y término
 * de cada actuación, vínculos actuación ↔ publicación y fecha de fijación de las publicaciones.
 * Solo corre si el caso recibió algo nuevo o el último recálculo tiene más de RECALCULO_HORAS.
 */
final class RecalculadorFijacion
{
    /** @var array<int, true> ids de actuaciones creadas en la corrida en curso */
    private array $actuacionesCreadas = [];

    public function __construct(
        private readonly BandejaSalida $bandeja,
        private readonly ParserPortal $parser,
        private readonly CalculadoraFijacion $calculadora,
    ) {}

    /**
     * @param  array<int, true>  $actuacionesCreadas  las nuevas de esta corrida (no emiten ActuacionActualizada)
     */
    public function recalcularSiHaceFalta(Caso $caso, ResultadoRecoleccion $r, array $actuacionesCreadas): void
    {
        $viejo = $caso->fijacion_recalculada_at === null || $caso->fijacion_recalculada_at->lte(now()->subHours(ReconciliadorCaso::RECALCULO_HORAS));
        if (! $viejo && $r->totalNuevos() === 0 && $r->reasignadas === 0) {
            return;
        }
        $this->actuacionesCreadas = $actuacionesCreadas;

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
        $delEstado = $this->vinculosEstadoPdf($actuaciones->pluck('id')->all());

        $this->bandeja->transaccion(function () use ($actuaciones, $calculo, $documentosCpnu, $delEstado) {
            foreach ($actuaciones as $a) {
                $res = $calculo->resultados[$a->id] ?? null;
                if ($res !== null && isset($delEstado[$a->id])) {
                    $res = $this->resultadoEstadoPdf($res, $delEstado[$a->id]);
                }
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
                    'numero_estado' => TextoFuente::corto($res->numeroEstado),
                ]);
                if ($res->fecha !== $anterior && ! $esNueva) {
                    $a->actualizada_at = now();
                }
                if (! $a->isDirty()) {
                    continue;
                }
                $a->save();
                if ($res->fecha !== null && $res->fecha !== $anterior && ! $esNueva) {
                    $this->bandeja->encolar(new ActuacionActualizada($a->id, $anterior, $res->fecha));
                }
            }

            $this->sincronizarVinculos($actuaciones->pluck('id')->all(), $calculo->vinculos, $documentosCpnu, $delEstado);
        });
    }

    /**
     * Vínculos alta que dejó ResolverFilaEstado (origen estado_fila) al confirmar con CPNU una
     * fila de un estado leído de su PDF. La fecha es la del estado de ESA fila
     * (estado_filas.fecha_estado; un PDF puede traer varios estados), es cierta (origen
     * estado_pdf) y prevalece sobre la regla de fijación. Los demás vínculos alta los sigue
     * decidiendo el recálculo.
     *
     * @param  list<int>  $actuacionIds
     * @return array<int, list<array{publicacion_id: int, fecha: string, numero: ?string}>>
     */
    private function vinculosEstadoPdf(array $actuacionIds): array
    {
        $out = [];
        DB::table('actuacion_publicacion')
            ->join('publicaciones', 'publicaciones.id', '=', 'actuacion_publicacion.publicacion_id')
            ->join('estado_filas', 'estado_filas.id', '=', 'actuacion_publicacion.estado_fila_id')
            ->whereIn('actuacion_publicacion.actuacion_id', $actuacionIds)
            ->where('actuacion_publicacion.confianza', VinculadorPublicaciones::ALTA)
            ->where('actuacion_publicacion.origen', ResolverFilaEstado::ORIGEN_VINCULO)
            ->whereNotNull('publicaciones.estado_leido_at')
            ->orderBy('publicaciones.id')
            ->get(['actuacion_publicacion.actuacion_id', 'publicaciones.id', 'estado_filas.fecha_estado', 'publicaciones.numero_estado'])
            ->each(function ($v) use (&$out) {
                $out[(int) $v->actuacion_id][] = [
                    'publicacion_id' => (int) $v->id,
                    'fecha' => substr((string) $v->fecha_estado, 0, 10),
                    'numero' => $v->numero_estado,
                ];
            });

        return $out;
    }

    /**
     * Resultado con la fecha del estado leído. Varios estados con fechas distintas: la más
     * temprana, ambigua. El término calculado se conserva.
     *
     * @param  list<array{publicacion_id: int, fecha: string, numero: ?string}>  $estados
     */
    private function resultadoEstadoPdf(ResultadoFijacion $res, array $estados): ResultadoFijacion
    {
        $fechas = array_values(array_unique(array_column($estados, 'fecha')));
        sort($fechas);
        $numeros = array_values(array_unique(array_map(fn ($e) => (string) $e['numero'],
            array_filter($estados, fn ($e) => $e['fecha'] === $fechas[0]))));

        return new ResultadoFijacion(
            $fechas[0],
            ResultadoFijacion::ORIGEN_ESTADO_PDF,
            count($numeros) === 1 && $numeros[0] !== '' ? $numeros[0] : null,
            count($fechas) > 1,
            $res->terminoInicial,
            $res->terminoFinal,
        );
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

        $this->bandeja->transaccion(function () use ($delCaso, $fechas) {
            foreach ($delCaso as $p) {
                // Estado leído de su PDF: su fecha es cierta y no se recalcula del título.
                if ($p->estado_leido_at !== null || ! array_key_exists($p->id, $fechas)) {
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
            // Para estados, la fecha de su nombre: se recalcula del título para no depender de lo
            // guardado, salvo que el estado se haya leído de su PDF (fecha cierta).
            $p->tipo === PublicacionDatos::ESTADO
                ? ($p->estado_leido_at !== null && $p->fecha_fijacion !== null ? $p->fecha_fijacion->format('Y-m-d') : $this->parser->fechaFijacionDeEstado($p->titulo))
                : null,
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
            $porTitulo[TextoFuente::nombreArchivo($p->titulo)][] = $p->id;
        }

        $mapa = [];
        foreach ($actuaciones as $a) {
            foreach ($a->documentos as $d) {
                foreach ($porTitulo[TextoFuente::nombreArchivo($d->nombre)] ?? [] as $pubId) {
                    $mapa[$a->id][] = $pubId;
                }
            }
            if (isset($mapa[$a->id])) {
                $mapa[$a->id] = array_values(array_unique($mapa[$a->id]));
            }
        }

        return $mapa;
    }

    /**
     * Deja en actuacion_publicacion exactamente los vínculos calculados para las actuaciones de
     * la instancia: los del vinculador (alta|por_revisar), los del documento de CPNU (alta) y los
     * de ResolverFilaEstado (origen estado_fila; no los calcula la regla: se conservan).
     *
     * @param  list<int>  $actuacionIds
     * @param  list<array{0:int,1:int,2:string}>  $vinculos
     * @param  array<int, int[]>  $documentosCpnu
     * @param  array<int, list<array{publicacion_id: int, fecha: string, numero: ?string}>>  $delEstado
     */
    private function sincronizarVinculos(array $actuacionIds, array $vinculos, array $documentosCpnu, array $delEstado = []): void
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
        // Los de ResolverFilaEstado mandan: se aplican al final y el vinculador nunca les cambia
        // la confianza ni el origen (si no, el vínculo cierto se perdería en el recálculo).
        $confirmados = [];
        foreach ($delEstado as $actId => $estados) {
            foreach ($estados as $e) {
                $confirmados["{$actId}-{$e['publicacion_id']}"] = true;
                unset($deseados["{$actId}-{$e['publicacion_id']}"]);
            }
        }

        $actuales = DB::table('actuacion_publicacion')->whereIn('actuacion_id', $actuacionIds)->get();
        foreach ($actuales as $fila) {
            $clave = "{$fila->actuacion_id}-{$fila->publicacion_id}";
            if (isset($confirmados[$clave])) {
                continue; // fila origen estado_fila confirmada: intacta
            }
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
