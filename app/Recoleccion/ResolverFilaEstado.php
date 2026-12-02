<?php

namespace App\Recoleccion;

use App\Dominio\Fijacion\VinculadorPublicaciones;
use App\Models\Actuacion;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Models\Seguimiento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resuelve la asignación de una fila de estado tras consultar CPNU (ruling del dueño, Plan 2c:
 * que nada quede por revisar). La llama la reconciliación prioritaria (Task 4) después de traer
 * las actuaciones del caso.
 *
 * 1. CPNU tiene en esa instancia una actuación con fecha_actuacion == fecha del auto: automatica,
 *    confirmada_cpnu_at y vínculo actuacion_publicacion alta (la fijación sale del estado:
 *    origen estado_pdf). Con varias actuaciones ese día, alta solo la única cuyo nombre encaja
 *    con la anotación; si no hay una sola, todas quedan por_revisar (la fila sí se confirma).
 * 2. Si no, y la instancia es privada o CPNU no muestra nada (solo portal o sin actuaciones), el
 *    radicado coincide con UNA sola instancia seguida y el juzgado del estado es su despacho:
 *    automatica_media.
 * 3. Si no, por_revisar.
 *
 * Una fila sin instancia la busca de nuevo (CPNU pudo traer la instancia nueva), solo entre las
 * instancias seguidas del juzgado del estado (directorio o comparador); entre varias, desempata
 * el juzgado actual confirmado del caso (Task 9). Nunca baja de
 * nivel: una fila automatica que no se confirma sigue automatica. caso_publicacion solo conoce
 * automatica|por_revisar: automatica_media se guarda allí como automatica con su instancia.
 */
final class ResolverFilaEstado
{
    /** actuacion_publicacion.origen de los vínculos que deja este resolvedor. */
    public const ORIGEN_VINCULO = 'estado_fila';

    private const NIVEL = [EstadoFila::POR_REVISAR => 0, EstadoFila::AUTOMATICA_MEDIA => 1, EstadoFila::AUTOMATICA => 2];

    public function __construct(private readonly CoincidenciaEstado $coincidencia = new CoincidenciaEstado) {}

    /** @return string la asignación resultante */
    public function resolver(EstadoFila $fila): string
    {
        $publicacion = $fila->publicacion()->firstOrFail();
        $candidatas = $this->coincidencia->instanciasSeguidas([$fila->radicado])->get($fila->radicado, collect());
        // Sin instancia: se busca de nuevo, solo entre las del juzgado del estado.
        $delJuzgado = $candidatas->filter(fn (Instancia $i) => $this->coincidencia->juzgadoCoincide($i, (string) $publicacion->titulo));
        $instancia = $fila->instancia_id !== null
            ? Instancia::find($fila->instancia_id)
            : ($delJuzgado->count() === 1 ? $delJuzgado->first() : $this->desempate($delJuzgado, (int) $fila->caso_id));

        $nueva = EstadoFila::POR_REVISAR;
        $confirmada = null;
        $vinculos = [];
        if ($instancia !== null && $fila->fecha_auto !== null) {
            $actuaciones = Actuacion::where('instancia_id', $instancia->id)->orderBy('id')->get(['id', 'nombre', 'fecha_actuacion', 'es_fijacion_estado']);
            $delDia = $actuaciones->filter(fn (Actuacion $a) => ! $this->esFijacion($a)
                && $a->fecha_actuacion?->toDateString() === $fila->fecha_auto->toDateString());

            if ($delDia->isNotEmpty()) {
                $nueva = EstadoFila::AUTOMATICA;
                $confirmada = now();
                $vinculos = $this->vinculos($delDia, $fila->anotacion);
            } elseif (($instancia->es_privado || $instancia->solo_portal || $actuaciones->isEmpty())
                && $candidatas->count() === 1 && (int) $candidatas->first()->id === (int) $instancia->id
                && $this->coincidencia->juzgadoCoincide($instancia, (string) $publicacion->titulo)) {
                $nueva = EstadoFila::AUTOMATICA_MEDIA;
            }
        }
        if (self::NIVEL[$nueva] < self::NIVEL[$fila->asignacion] && $confirmada === null) {
            $nueva = $fila->asignacion;
        }

        DB::transaction(function () use ($fila, $instancia, $nueva, $confirmada, $vinculos, $publicacion) {
            $fila->fill(['asignacion' => $nueva]);
            if ($nueva !== EstadoFila::POR_REVISAR && $instancia !== null) {
                $fila->instancia_id = $instancia->id;
            }
            if ($confirmada !== null) {
                $fila->confirmada_cpnu_at ??= $confirmada;
            }
            if ($fila->isDirty()) {
                $fila->save();
            }

            foreach ($vinculos as $actuacionId => $confianza) {
                $this->vincular($actuacionId, $publicacion->id, $confianza, $fila->id);
            }
            if ($vinculos !== []) {
                // La fijación cierta del estado (estado_pdf) entra en el próximo recálculo.
                DB::table('casos')->where('id', $fila->caso_id)->update(['fijacion_recalculada_at' => null]);
            }

            if ($nueva !== EstadoFila::POR_REVISAR && $instancia !== null) {
                $regla = $fila->confirmada_cpnu_at !== null ? ReconciliadorPortal::REGLA_CPNU : ReconciliadorPortal::REGLA_ESTADO_PDF;
                DB::table('caso_publicacion')
                    ->where('publicacion_id', $publicacion->id)->where('caso_id', $fila->caso_id)
                    ->where(fn ($q) => $q->where('asignacion', 'por_revisar')->orWhereNull('instancia_id'))
                    ->update(['instancia_id' => $instancia->id, 'asignacion' => 'automatica', 'asignacion_regla' => $regla, 'updated_at' => now()]);
                // La misma instancia por una regla más débil: queda con la de este resolvedor.
                DB::table('caso_publicacion')
                    ->where('publicacion_id', $publicacion->id)->where('caso_id', $fila->caso_id)->where('instancia_id', $instancia->id)
                    ->where(fn ($q) => $q->whereNull('asignacion_regla')->orWhereIn('asignacion_regla', [ReconciliadorPortal::REGLA_NOMBRE, ReconciliadorPortal::REGLA_RADICADO_EXACTO]))
                    ->update(['asignacion_regla' => $regla, 'updated_at' => now()]);
            }
        });

        return $nueva;
    }

    /**
     * Varias instancias del juzgado del estado: desempata el juzgado actual confirmado del caso
     * (Task 9), solo entre ellas (ya aceptan el juzgado del estado).
     *
     * @param  Collection<int, Instancia>  $delJuzgado
     */
    private function desempate(Collection $delJuzgado, int $casoId): ?Instancia
    {
        if ($delJuzgado->count() < 2) {
            return null;
        }

        return $this->coincidencia->desempatar($delJuzgado, $delJuzgado, null, Seguimiento::codigosConfirmados([$casoId])[$casoId] ?? null);
    }

    private function esFijacion(Actuacion $a): bool
    {
        return $a->es_fijacion_estado || VinculadorPublicaciones::normalizar($a->nombre) === 'fijacion estado';
    }

    /**
     * @param  Collection<int, Actuacion>  $delDia
     * @return array<int, string> actuacion_id => confianza
     */
    private function vinculos(Collection $delDia, string $anotacion): array
    {
        if ($delDia->count() === 1) {
            return [(int) $delDia->first()->id => VinculadorPublicaciones::ALTA];
        }
        $texto = array_flip(explode(' ', VinculadorPublicaciones::normalizar($anotacion)));
        $encajan = $delDia->filter(function (Actuacion $a) use ($texto) {
            $palabras = array_filter(explode(' ', VinculadorPublicaciones::normalizar($a->nombre)));

            return $palabras !== [] && array_diff($palabras, array_keys($texto)) === [];
        });
        if ($encajan->count() === 1) {
            return [(int) $encajan->first()->id => VinculadorPublicaciones::ALTA];
        }

        return $delDia->mapWithKeys(fn (Actuacion $a) => [(int) $a->id => VinculadorPublicaciones::POR_REVISAR])->all();
    }

    /** Vínculo con origen estado_fila: el recálculo lo conserva y da la fijación estado_pdf. */
    private function vincular(int $actuacionId, int $publicacionId, string $confianza, int $filaId): void
    {
        $datos = ['confianza' => $confianza, 'origen' => self::ORIGEN_VINCULO, 'estado_fila_id' => $filaId, 'updated_at' => now()];
        $existente = DB::table('actuacion_publicacion')->where('actuacion_id', $actuacionId)->where('publicacion_id', $publicacionId)->first();
        if ($existente === null) {
            DB::table('actuacion_publicacion')->insert($datos + [
                'actuacion_id' => $actuacionId, 'publicacion_id' => $publicacionId, 'created_at' => now(),
            ]);
        } elseif ($existente->confianza !== VinculadorPublicaciones::ALTA || $confianza === VinculadorPublicaciones::ALTA) {
            DB::table('actuacion_publicacion')->where('id', $existente->id)->update($datos);
        }
    }
}
