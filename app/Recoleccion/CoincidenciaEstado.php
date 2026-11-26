<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Models\Seguimiento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cruce de las filas de un estado con lo que seguimos (Plan 2c, Task 3). Una instancia es
 * "seguida" si su radicado está en seguimiento_radicados de un seguimiento activo hoy del mismo
 * caso (la misma definición que DirectorioDespachos::pendientes()).
 */
final class CoincidenciaEstado
{
    /**
     * Instancias seguidas con estos radicados exactos, agrupadas por radicado.
     *
     * @param  list<string>  $radicados
     * @return Collection<string, Collection<int, Instancia>>
     */
    public function instanciasSeguidas(array $radicados): Collection
    {
        if ($radicados === []) {
            return collect();
        }
        $ids = DB::table('instancias')
            ->join('seguimiento_radicados', 'seguimiento_radicados.radicado', '=', 'instancias.radicado')
            ->join('seguimientos', function ($j) {
                $j->on('seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
                    ->on('seguimientos.caso_id', '=', 'instancias.caso_id');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->select('id'))
            ->whereIn('instancias.radicado', array_values(array_unique($radicados)))
            ->distinct()
            ->pluck('instancias.id');

        return Instancia::whereIn('id', $ids)->orderBy('id')->get()->groupBy('radicado');
    }

    /**
     * Casos seguidos hoy por radicado_base (21 dígitos), para radicados sin instancia seguida.
     *
     * @param  list<string>  $bases
     * @return array<string, int> radicado_base => caso_id
     */
    public function casosSeguidosPorBase(array $bases): array
    {
        if ($bases === []) {
            return [];
        }

        return DB::table('casos')
            ->whereIn('radicado_base', array_values(array_unique($bases)))
            ->whereIn('id', Seguimiento::sinAislamiento()->activoHoy()->select('caso_id'))
            ->pluck('id', 'radicado_base')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Instancia de la fila entre las candidatas (mismo radicado). Con una sola, esa. Con varias:
     * la única cuyo despacho es este juzgado en el directorio; si no, la única que acepta el
     * comparador con el juzgado del estado. Si no hay una sola, null (nunca se adivina).
     *
     * @param  Collection<int, Instancia>  $candidatas
     */
    public function elegir(Collection $candidatas, ?DespachoPortal $juzgado, string $nombreEnEstado): ?Instancia
    {
        if ($candidatas->count() === 1) {
            return $candidatas->first();
        }
        if ($candidatas->isEmpty()) {
            return null;
        }
        if ($juzgado !== null) {
            $porDirectorio = $candidatas->filter(fn (Instancia $i) => DespachoPortal::normalizarNombre($i->despacho_nombre) === $juzgado->despacho_nombre);
            if ($porDirectorio->count() === 1) {
                return $porDirectorio->first();
            }
        }
        $porComparador = $candidatas->filter(fn (Instancia $i) => trim((string) $i->despacho_nombre) !== ''
            && ComparadorDespachos::coincide($i->despacho_nombre, $nombreEnEstado));

        return $porComparador->count() === 1 ? $porComparador->first() : null;
    }

    /**
     * ¿El juzgado del estado (por el título de su publicación) es el despacho de la instancia?
     * Sí si la fila del directorio de ese despacho tiene el prefijo del título (principal o
     * alterno), o si el comparador acepta el nombre de CPNU contra el prefijo.
     */
    public function juzgadoCoincide(Instancia $instancia, string $tituloEstado): bool
    {
        $nombre = DespachoPortal::normalizarNombre($instancia->despacho_nombre);
        $leido = PrefijoEstado::deTitulo($tituloEstado);
        if ($nombre === '' || $leido === null) {
            return false;
        }
        $fila = DespachoPortal::where('despacho_nombre', $nombre)->first();
        if ($fila !== null && in_array($leido['prefijo'], array_merge([(string) $fila->prefijo_portal], (array) $fila->prefijos_alternos), true)) {
            return true;
        }

        return ComparadorDespachos::coincide($nombre, $leido['prefijo']);
    }
}
