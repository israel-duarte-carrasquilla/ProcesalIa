<?php

namespace App\Recoleccion;

use App\Dominio\Estados\EstadoLeido;
use App\Dominio\Estados\FilaEstado;
use App\Events\PublicacionNueva;
use App\Fuentes\Portal\ResultadoPortal;
use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Models\Publicacion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Guarda un estado leído de su PDF (Plan 2c, Task 3): la publicación (tipo estado, número,
 * fecha de fijación cierta, incompleto, leída) y, de sus filas, SOLO las de radicados de casos
 * seguidos (estado_filas y caso_publicacion). Las filas ajenas no se guardan.
 *
 * Asignación de cada fila (ruling del dueño):
 * - instancia seguida con ese radicado exacto y del juzgado de este estado (directorio o
 *   comparador, aunque sea la única) y estado completo: automatica en estado_filas y en
 *   caso_publicacion; si el juzgado no es el suyo, por_revisar sin instancia;
 * - estado incompleto: por_revisar, con la instancia candidata en estado_filas (la reconciliación
 *   prioritaria la resuelve con ResolverFilaEstado);
 * - sin instancia seguida pero con el caso (21 dígitos) seguido: instancia nueva posible,
 *   por_revisar sin instancia.
 * caso_publicacion es una fila por caso: automatica solo si todas las filas del caso en la
 * publicación son automaticas con la misma instancia; si no, por_revisar sin instancia. Nunca
 * baja una fila ya automatica.
 */
final class RegistradorEstado
{
    private readonly BandejaSalida $bandeja;

    public function __construct(
        DespachadorNovedades $despachador,
        private readonly CoincidenciaEstado $coincidencia = new CoincidenciaEstado,
    ) {
        $this->bandeja = new BandejaSalida($despachador);
    }

    /**
     * Devuelve también la publicación y la fecha del estado principal (el de $dia, o el primero).
     *
     * @param  list<EstadoLeido>  $estados  no vacía
     * @return array{publicacion_id: int, fecha: string, filas: int, casos: list<int>, incompletos: int}
     */
    public function registrar(ResultadoPortal $res, ?string $urlPdf, array $estados, DespachoPortal $juzgado, string $dia): array
    {
        $principal = collect($estados)->first(fn (EstadoLeido $e) => $e->fecha === $dia) ?? $estados[0];
        $incompletos = count(array_filter($estados, fn (EstadoLeido $e) => $e->incompleto));

        /** @var list<array{0: EstadoLeido, 1: FilaEstado}> $filas */
        $filas = [];
        foreach ($estados as $e) {
            foreach ($e->filas as $f) {
                $filas[] = [$e, $f];
            }
        }
        $radicados = array_values(array_unique(array_map(fn ($p) => $p[1]->radicado23, $filas)));
        $candidatas = $this->coincidencia->instanciasSeguidas($radicados);
        $sinInstancia = array_values(array_filter($radicados, fn ($r) => ! $candidatas->has($r)));
        $casosPorBase = $this->coincidencia->casosSeguidosPorBase(array_map(fn ($r) => substr($r, 0, 21), $sinInstancia));

        $guardadas = 0;
        $casos = [];
        $pubId = 0;
        $this->bandeja->transaccion(function () use ($res, $urlPdf, $principal, $incompletos, $filas, $candidatas, $casosPorBase, $juzgado, &$guardadas, &$casos, &$pubId) {
            $pub = $this->publicacion($res, $urlPdf, $principal, $incompletos > 0);
            $pubId = (int) $pub->id;

            /** @var array<int, list<array{0: ?int, 1: string}>> $porCaso caso => [instancia, asignación] */
            $porCaso = [];
            foreach ($filas as [$estado, $fila]) {
                $deRadicado = $candidatas->get($fila->radicado23);
                if ($deRadicado !== null) {
                    $instancia = $this->coincidencia->elegir($deRadicado, $juzgado, $estado->juzgado);
                    $casoId = (int) $deRadicado->first()->caso_id;
                } elseif (isset($casosPorBase[substr($fila->radicado23, 0, 21)])) {
                    $instancia = null;
                    $casoId = $casosPorBase[substr($fila->radicado23, 0, 21)];
                } else {
                    continue; // radicado ajeno: no se guarda nada
                }
                $asignacion = $instancia !== null && ! $estado->incompleto ? EstadoFila::AUTOMATICA : EstadoFila::POR_REVISAR;
                $this->guardarFila($pub, $casoId, $instancia, $estado, $fila, $asignacion);
                $guardadas++;
                $porCaso[$casoId][] = [$instancia?->id, $asignacion];
            }

            foreach ($porCaso as $casoId => $asignadas) {
                $instancias = array_unique(array_map(fn ($a) => (string) $a[0], $asignadas));
                $todas = count(array_filter($asignadas, fn ($a) => $a[1] === EstadoFila::AUTOMATICA)) === count($asignadas);
                $instanciaId = $todas && count($instancias) === 1 ? $asignadas[0][0] : null;
                $this->vincularConCaso($pub->id, (int) $casoId, $instanciaId);
            }
            $casos = array_map('intval', array_keys($porCaso));
        });

        return ['publicacion_id' => $pubId, 'fecha' => $principal->fecha, 'filas' => $guardadas, 'casos' => $casos, 'incompletos' => $incompletos];
    }

    /**
     * El PDF de este resultado no se pudo leer como estado: se guarda la publicación (solo
     * metadatos) con lectura_fallida_at, para no volver a descargar ese archivo.
     */
    public function marcarLecturaFallida(ResultadoPortal $res, ?string $urlPdf): void
    {
        DB::transaction(function () use ($res, $urlPdf) {
            $pub = $this->existenteOnueva($res);
            $pub->tipo ??= 'estado';
            if ($pub->url_pdf === null && $urlPdf !== null) {
                $pub->fill(['url_pdf' => $urlPdf, 'url_pdf_intentos' => (int) $pub->url_pdf_intentos + 1, 'url_pdf_intentado_at' => now()]);
            }
            $pub->lectura_fallida_at = now();
            $pub->save();
        });
    }

    private function existenteOnueva(ResultadoPortal $res): Publicacion
    {
        [$columna, $id] = $res->columnaIdentidad();

        return Publicacion::where($columna, $id)->lockForUpdate()->first() ?? new Publicacion([
            $columna => $id,
            'titulo' => TextoFuente::corto($res->titulo),
            'subida_at' => $res->subidaAt === null ? null : Carbon::instance($res->subidaAt)->utc(),
            'subida_por' => TextoFuente::corto($res->subidaPor),
            'url_vista' => $res->urlVista,
            'extracto' => $res->extracto,
            'vista_primera_vez_at' => now(),
        ]);
    }

    private function publicacion(ResultadoPortal $res, ?string $urlPdf, EstadoLeido $principal, bool $incompleto): Publicacion
    {
        $pub = $this->existenteOnueva($res);
        $pub->fill([
            'tipo' => 'estado',
            'numero_estado' => TextoFuente::corto($principal->numero !== '' ? $principal->numero : $pub->numero_estado),
            'fecha_fijacion' => $principal->fecha,
            'estado_incompleto' => $incompleto,
            'estado_leido_at' => now(),
        ]);
        if ($pub->url_pdf === null && $urlPdf !== null) {
            $pub->fill(['url_pdf' => $urlPdf, 'url_pdf_intentos' => (int) $pub->url_pdf_intentos + 1, 'url_pdf_intentado_at' => now()]);
        }
        $pub->save();

        return $pub;
    }

    private function guardarFila(Publicacion $pub, int $casoId, ?Instancia $instancia, EstadoLeido $estado, FilaEstado $fila, string $asignacion): void
    {
        $hash = EstadoFila::hash($fila->anotacion);
        $existente = EstadoFila::where('publicacion_id', $pub->id)->where('radicado', $fila->radicado23)
            ->where('anotacion_hash', $hash)
            ->when($fila->fechaAuto === null, fn ($q) => $q->whereNull('fecha_auto'), fn ($q) => $q->whereDate('fecha_auto', $fila->fechaAuto))
            ->first();
        if ($existente !== null) {
            return; // ya guardada (la resuelve ResolverFilaEstado; no se baja de nivel)
        }
        EstadoFila::create([
            'publicacion_id' => $pub->id,
            'caso_id' => $casoId,
            'instancia_id' => $instancia?->id,
            'radicado' => $fila->radicado23,
            'fecha_estado' => $estado->fecha,
            'fecha_auto' => $fila->fechaAuto,
            'anotacion' => $fila->anotacion,
            'anotacion_hash' => $hash,
            'asignacion' => $asignacion,
        ]);
    }

    /** caso_publicacion nueva (con su evento y la novedad del caso) o mejorada a automatica. */
    private function vincularConCaso(int $publicacionId, int $casoId, ?int $instanciaId): void
    {
        $actual = DB::table('caso_publicacion')->where('publicacion_id', $publicacionId)->where('caso_id', $casoId)->first();
        if ($actual === null) {
            DB::table('caso_publicacion')->insert([
                'publicacion_id' => $publicacionId,
                'caso_id' => $casoId,
                'instancia_id' => $instanciaId,
                'asignacion' => $instanciaId === null ? 'por_revisar' : 'automatica',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->bandeja->encolar(new PublicacionNueva($publicacionId, $casoId));
            Caso::find($casoId)?->marcarNovedad(now());

            return;
        }
        if ($instanciaId !== null && $actual->asignacion === 'por_revisar') {
            DB::table('caso_publicacion')->where('id', $actual->id)
                ->update(['instancia_id' => $instanciaId, 'asignacion' => 'automatica', 'updated_at' => now()]);
        }
    }
}
