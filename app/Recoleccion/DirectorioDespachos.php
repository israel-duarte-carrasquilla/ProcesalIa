<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Models\DespachoPortal;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Directorio de juzgados en el portal (Plan 2c, Task 2): qué prefijo usa el portal en los
 * títulos de los estados de cada despacho de CPNU, y qué juzgados debe cubrir una corrida.
 */
final class DirectorioDespachos
{
    private const LOTE = 1000;

    /**
     * Aprende prefijos de los títulos de las publicaciones guardadas. Cada prefijo va al
     * despacho_nombre de las instancias a las que ya se asignaron sus publicaciones (el más
     * frecuente) o, si no hay asignación, al único nombre de despacho que ComparadorDespachos
     * acepta. Si un despacho queda con varios prefijos, gana el del estado más reciente. Nunca
     * pisa una fila manual.
     *
     * @return int despachos con prefijo aprendido (creados, actualizados o ya al día)
     */
    public function aprender(): int
    {
        /** @var array<string, array{fecha: string, n: int, despachos: array<string, int>}> $prefijos */
        $prefijos = [];
        Publicacion::query()->select(['id', 'titulo'])->chunkById(self::LOTE, function (Collection $pubs) use (&$prefijos) {
            $deId = [];
            foreach ($pubs as $pub) {
                $leido = PrefijoEstado::deTitulo((string) $pub->titulo);
                if ($leido === null) {
                    continue;
                }
                $p = $leido['prefijo'];
                $deId[$pub->id] = $p;
                $prefijos[$p] ??= ['fecha' => $leido['fecha'], 'n' => 0, 'despachos' => []];
                $prefijos[$p]['n']++;
                $prefijos[$p]['fecha'] = max($prefijos[$p]['fecha'], $leido['fecha']);
            }
            if ($deId === []) {
                return;
            }
            $asignaciones = DB::table('caso_publicacion')
                ->join('instancias', 'instancias.id', '=', 'caso_publicacion.instancia_id')
                ->whereIn('caso_publicacion.publicacion_id', array_keys($deId))
                ->whereNotNull('instancias.despacho_nombre')
                ->get(['caso_publicacion.publicacion_id', 'instancias.despacho_nombre']);
            foreach ($asignaciones as $a) {
                if (trim((string) $a->despacho_nombre) === '') {
                    continue;
                }
                $p = $deId[(int) $a->publicacion_id];
                $prefijos[$p]['despachos'][$a->despacho_nombre] = ($prefijos[$p]['despachos'][$a->despacho_nombre] ?? 0) + 1;
            }
        });
        if ($prefijos === []) {
            return 0;
        }

        $candidatos = $this->nombresDeDespacho();
        /** @var array<string, array{prefijo: string, fecha: string, n: int}> $elegido despacho => prefijo */
        $elegido = [];
        foreach ($prefijos as $prefijo => $d) {
            $prefijo = (string) $prefijo;
            $despacho = $this->masFrecuente($d['despachos']) ?? $this->porComparador($prefijo, $candidatos);
            if ($despacho === null) {
                continue;
            }
            $actual = $elegido[$despacho] ?? null;
            if ($actual === null || [$d['fecha'], $d['n'], $prefijo] > [$actual['fecha'], $actual['n'], $actual['prefijo']]) {
                $elegido[$despacho] = ['prefijo' => $prefijo, 'fecha' => $d['fecha'], 'n' => $d['n']];
            }
        }

        $aprendidos = 0;
        DB::transaction(function () use ($elegido, &$aprendidos) {
            foreach ($elegido as $despacho => $e) {
                $fila = DespachoPortal::where('despacho_nombre', $despacho)->lockForUpdate()->first()
                    ?? new DespachoPortal(['despacho_nombre' => $despacho]);
                if ($fila->origen === DespachoPortal::MANUAL) {
                    continue;
                }
                $fila->fill(['prefijo_portal' => $e['prefijo'], 'origen' => DespachoPortal::APRENDIDO]);
                if ($fila->isDirty()) {
                    $fila->save();
                }
                $aprendidos++;
            }
        });

        return $aprendidos;
    }

    /**
     * Despachos (nombre de CPNU) de las instancias seguidas por un seguimiento activo hoy, con
     * su fila del directorio (o null). Es lo que una corrida debe cubrir. Las instancias sin
     * nombre de despacho no aparecen: se revisan por radicado.
     *
     * @return Collection<int, DespachoPendiente> ordenados por nombre
     */
    public function pendientes(): Collection
    {
        $nombres = DB::table('instancias')
            ->join('seguimiento_radicados', 'seguimiento_radicados.radicado', '=', 'instancias.radicado')
            ->join('seguimientos', function ($j) {
                $j->on('seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
                    ->on('seguimientos.caso_id', '=', 'instancias.caso_id');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->select('id'))
            ->whereNotNull('instancias.despacho_nombre')
            ->distinct()
            ->pluck('instancias.despacho_nombre')
            ->filter(fn ($n) => trim((string) $n) !== '')
            ->unique()
            ->sort(fn ($a, $b) => strcmp($a, $b))
            ->values();

        $filas = DespachoPortal::whereIn('despacho_nombre', $nombres)->get()->keyBy('despacho_nombre');

        return $nombres->map(fn (string $n) => new DespachoPendiente($n, $filas->get($n)));
    }

    /**
     * Juzgados con casos seguidos y sin prefijo: se revisan por radicado.
     *
     * @return Collection<int, DespachoPendiente>
     */
    public function sinPrefijo(): Collection
    {
        return $this->pendientes()->reject(fn (DespachoPendiente $d) => $d->tienePrefijo())->values();
    }

    /** @return list<string> nombres de despacho distintos de todas las instancias */
    private function nombresDeDespacho(): array
    {
        return DB::table('instancias')->whereNotNull('despacho_nombre')->distinct()
            ->pluck('despacho_nombre')
            ->filter(fn ($n) => trim((string) $n) !== '')
            ->values()->all();
    }

    /** @param  array<string, int>  $conteos */
    private function masFrecuente(array $conteos): ?string
    {
        if ($conteos === []) {
            return null;
        }
        // Mayor conteo; en empate, el nombre menor (determinista).
        uksort($conteos, fn ($a, $b) => [$conteos[$b], $a] <=> [$conteos[$a], $b]);

        return (string) array_key_first($conteos);
    }

    /**
     * Único nombre de CPNU que coincide con el prefijo, o null (ninguno o varios).
     *
     * El portal siempre da la categoría ("juzgado de circuito - familia 009 ...") y CPNU a veces
     * no ("JUZGADO 009 DE FAMILIA DE ..."). Si nadie coincide tal cual, se reintenta sin
     * "circuito" en el prefijo, solo contra nombres de CPNU que no traen ninguna categoría.
     *
     * @param  list<string>  $candidatos
     */
    private function porComparador(string $prefijo, array $candidatos): ?string
    {
        $coinciden = array_values(array_filter($candidatos, fn (string $n) => ComparadorDespachos::coincide($n, $prefijo)));
        if ($coinciden === []) {
            $sinCircuito = (string) preg_replace('/\bcircuito\b/u', ' ', $prefijo);
            $coinciden = array_values(array_filter($candidatos, fn (string $n) => $sinCircuito !== $prefijo
                && array_intersect(ComparadorDespachos::tokens($n), ComparadorDespachos::CATEGORIAS) === []
                && ComparadorDespachos::coincide($n, $sinCircuito)));
        }

        return count($coinciden) === 1 ? $coinciden[0] : null;
    }
}
