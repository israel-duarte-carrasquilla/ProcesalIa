<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\CodigoDespacho;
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
     * Instancia de la fila entre las candidatas (mismo radicado), SIEMPRE con el juzgado
     * comprobado, aunque haya una sola (un juzgado de ejecución publica procesos con los mismos
     * 23 dígitos que el de origen): la única cuyo despacho es este juzgado en el directorio (por
     * código real o por nombre); si
     * no, la única que acepta el comparador con el juzgado del estado. Si no hay una sola, desempata
     * el juzgado confirmado del caso (desempatar()); si tampoco, null (la fila queda por_revisar;
     * nunca se adivina).
     *
     * @param  Collection<int, Instancia>  $candidatas
     * @param  ?string  $confirmado  Seguimiento::codigosConfirmados() del caso
     */
    public function elegir(Collection $candidatas, ?DespachoPortal $juzgado, string $nombreEnEstado, ?string $confirmado = null): ?Instancia
    {
        $porDirectorio = collect();
        if ($juzgado !== null) {
            $porDirectorio = $candidatas->filter(fn (Instancia $i) => self::esDelJuzgado($i, $juzgado));
            if ($porDirectorio->count() === 1) {
                return $porDirectorio->first();
            }
        }
        $porComparador = $candidatas->filter(fn (Instancia $i) => trim((string) $i->despacho_nombre) !== ''
            && ComparadorDespachos::coincide($i->despacho_nombre, $nombreEnEstado));
        if ($porComparador->count() === 1) {
            return $porComparador->first();
        }

        return $this->desempatar($candidatas, $porDirectorio->count() > 1 ? $porDirectorio : $porComparador, $juzgado?->codigo, $confirmado);
    }

    /**
     * Desempate por el juzgado actual que la persona confirmó al registrar el caso (Task 9): la
     * única instancia con cod_despacho = $confirmado (real o provisional: el confirmado lo dice la
     * persona). Solo si el estado no es de otro juzgado:
     * - el juzgado del estado tiene ese mismo código: entre todas las candidatas;
     * - el juzgado no tiene código: solo entre las que ya lo aceptan ($empatadas, varias);
     * - el juzgado tiene otro código: nunca.
     *
     * @param  Collection<int, Instancia>  $candidatas
     * @param  Collection<int, Instancia>  $empatadas
     */
    public function desempatar(Collection $candidatas, Collection $empatadas, ?string $codigoJuzgado, ?string $confirmado): ?Instancia
    {
        if ($confirmado === null || ($codigoJuzgado !== null && $codigoJuzgado !== $confirmado)) {
            return null;
        }
        $base = $codigoJuzgado === $confirmado ? $candidatas : ($empatadas->count() > 1 ? $empatadas : collect());
        $elegidas = $base->filter(fn (Instancia $i) => (string) $i->cod_despacho === $confirmado);

        return $elegidas->count() === 1 ? $elegidas->first() : null;
    }

    /**
     * ¿El juzgado del estado (por el título de su publicación) es el despacho de la instancia?
     * Sí si una fila del directorio de ese despacho (por nombre o por código real) tiene el
     * prefijo del título (principal o alterno), o si el comparador acepta el nombre de CPNU
     * contra el prefijo.
     */
    public function juzgadoCoincide(Instancia $instancia, string $tituloEstado): bool
    {
        $nombre = DespachoPortal::normalizarNombre($instancia->despacho_nombre);
        $codigo = self::codigoReal($instancia);
        $leido = PrefijoEstado::deTitulo($tituloEstado);
        if (($nombre === '' && $codigo === null) || $leido === null) {
            return false;
        }
        $filas = DespachoPortal::query()
            ->where(function ($q) use ($nombre, $codigo) {
                $q->when($nombre !== '', fn ($q) => $q->orWhere('despacho_nombre', $nombre))
                    ->when($codigo !== null, fn ($q) => $q->orWhere('codigo', $codigo));
            })
            ->get();
        foreach ($filas as $fila) {
            if (in_array($leido['prefijo'], array_merge([(string) $fila->prefijo_portal], (array) $fila->prefijos_alternos), true)) {
                return true;
            }
        }

        return $nombre !== '' && ComparadorDespachos::coincide($nombre, $leido['prefijo']);
    }

    /**
     * Código del juzgado que publicó, por el prefijo del título (principal o alterno) y el codigo
     * de las filas del directorio con ese prefijo; null si el título no trae prefijo, si ninguna
     * fila con ese prefijo tiene código o si tienen códigos distintos. Las filas con prefijo se
     * leen una vez por instancia de esta clase (solo cuando hace falta).
     */
    public function codigoDeTitulo(string $titulo): ?string
    {
        $leido = PrefijoEstado::deTitulo($titulo);
        if ($leido === null) {
            return null;
        }
        if ($this->codigosPorPrefijo === null) {
            $this->codigosPorPrefijo = [];
            DespachoPortal::query()->whereNotNull('codigo')->whereNotNull('prefijo_portal')
                ->get(['codigo', 'prefijo_portal', 'prefijos_alternos'])
                ->each(function (DespachoPortal $f) {
                    foreach (array_merge([(string) $f->prefijo_portal], (array) $f->prefijos_alternos) as $p) {
                        $this->codigosPorPrefijo[(string) $p][(string) $f->codigo] = true;
                    }
                });
        }
        $codigos = $this->codigosPorPrefijo[$leido['prefijo']] ?? [];

        return count($codigos) === 1 ? (string) array_key_first($codigos) : null;
    }

    /** @var array<string, array<string, true>>|null prefijo => códigos del directorio */
    private ?array $codigosPorPrefijo = null;

    /** ¿La instancia es de ese juzgado del directorio? Por código real y, si no, por nombre. */
    private static function esDelJuzgado(Instancia $i, DespachoPortal $juzgado): bool
    {
        $codigo = self::codigoReal($i);
        if ($codigo !== null && $juzgado->codigo !== null && $codigo === $juzgado->codigo) {
            return true;
        }

        return DespachoPortal::normalizarNombre($i->despacho_nombre) === $juzgado->despacho_nombre;
    }

    private static function codigoReal(Instancia $i): ?string
    {
        $codigo = (string) $i->cod_despacho;

        return ! $i->cod_despacho_provisional && CodigoDespacho::valido($codigo) ? $codigo : null;
    }
}
