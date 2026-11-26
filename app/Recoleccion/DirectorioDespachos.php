<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Models\DespachoPortal;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Directorio de juzgados en el portal (Plan 2c, Task 2): qué prefijo usa el portal en los
 * títulos de los estados de cada despacho de CPNU, y qué debe cubrir una corrida:
 * - pendientes(): juzgados (nombre de CPNU, normalizado) con instancias seguidas hoy, con su
 *   fila del directorio; los que no tienen prefijo (sinPrefijo()) se revisan por radicado;
 * - radicadosSinDespacho(): radicados seguidos hoy sin instancia o con alguna instancia sin
 *   nombre de despacho; no caen en ningún juzgado y también se revisan por radicado.
 */
final class DirectorioDespachos
{
    private const LOTE = 1000;

    /** Ventana (días) en la que se cuenta la frecuencia de cada prefijo. */
    public const VENTANA_DIAS = 60;

    public const MAX_ALTERNOS = 3;

    /**
     * Aprende prefijos de los títulos de los estados guardados (tipo estado, o con etiqueta de
     * estado por si la clasificación falló). Cada prefijo va al despacho_nombre de las instancias
     * a las que ya se asignaron sus publicaciones (el más frecuente) o, si no hay asignación, al
     * único nombre de despacho que acepta el comparador. Por despacho gana el prefijo más
     * frecuente en los últimos 60 días (empate: el más reciente); hasta 3 de los demás vistos en
     * la ventana quedan en prefijos_alternos. Nunca pisa una fila manual.
     *
     * @return int despachos con prefijo aprendido (creados, actualizados o ya al día)
     */
    public function aprender(): int
    {
        $desde = now(config('app.display_timezone'))->subDays(self::VENTANA_DIAS)->toDateString();
        /** @var array<string, array{fecha: string, n: int, despachos: array<string, int>}> $prefijos */
        $prefijos = [];
        Publicacion::query()
            ->select(['id', 'titulo', 'tipo'])
            ->where(fn ($q) => $q->where('tipo', 'estado')->orWhere('titulo', 'like', '%estado%'))
            ->chunkById(self::LOTE, function (Collection $pubs) use (&$prefijos, $desde) {
                $deId = [];
                foreach ($pubs as $pub) {
                    $titulo = (string) $pub->titulo;
                    if ($pub->tipo !== 'estado' && ! PrefijoEstado::empiezaConEtiqueta($titulo)) {
                        continue;
                    }
                    $leido = PrefijoEstado::deTitulo($titulo);
                    if ($leido === null) {
                        continue;
                    }
                    $p = $leido['prefijo'];
                    $deId[$pub->id] = $p;
                    $prefijos[$p] ??= ['fecha' => $leido['fecha'], 'n' => 0, 'despachos' => []];
                    $prefijos[$p]['fecha'] = max($prefijos[$p]['fecha'], $leido['fecha']);
                    if ($leido['fecha'] >= $desde) {
                        $prefijos[$p]['n']++;
                    }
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
                    $nombre = DespachoPortal::normalizarNombre($a->despacho_nombre);
                    if ($nombre === '') {
                        continue;
                    }
                    $p = $deId[(int) $a->publicacion_id];
                    $prefijos[$p]['despachos'][$nombre] = ($prefijos[$p]['despachos'][$nombre] ?? 0) + 1;
                }
            });
        if ($prefijos === []) {
            return 0;
        }

        $candidatos = $this->nombresDeDespacho();
        /** @var array<string, list<array{prefijo: string, fecha: string, n: int}>> $porDespacho */
        $porDespacho = [];
        foreach ($prefijos as $prefijo => $d) {
            $prefijo = (string) $prefijo;
            $despacho = $this->masFrecuente($d['despachos']) ?? $this->porComparador($prefijo, $candidatos);
            if ($despacho !== null) {
                $porDespacho[$despacho][] = ['prefijo' => $prefijo, 'fecha' => $d['fecha'], 'n' => $d['n']];
            }
        }

        $aprendidos = 0;
        foreach ($porDespacho as $despacho => $opciones) {
            // Más frecuente en la ventana; empate: más reciente; luego el texto (determinista).
            usort($opciones, fn ($a, $b) => [$b['n'], $b['fecha'], $a['prefijo']] <=> [$a['n'], $a['fecha'], $b['prefijo']]);
            $alternos = array_slice(array_column(array_filter(array_slice($opciones, 1), fn ($o) => $o['n'] > 0), 'prefijo'), 0, self::MAX_ALTERNOS);
            if ($this->guardar((string) $despacho, $opciones[0]['prefijo'], $alternos === [] ? null : array_values($alternos))) {
                $aprendidos++;
            }
        }

        return $aprendidos;
    }

    /**
     * Despachos (nombre de CPNU normalizado) de las instancias seguidas por un seguimiento activo
     * hoy, con su fila del directorio (o null). Es lo que una corrida debe cubrir por juzgado.
     * Las instancias sin nombre de despacho quedan en radicadosSinDespacho().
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
            ->map(fn ($n) => DespachoPortal::normalizarNombre($n))
            ->filter(fn (string $n) => $n !== '')
            ->unique()
            ->sort(fn ($a, $b) => strcmp($a, $b))
            ->values();

        $filas = DespachoPortal::whereIn('despacho_nombre', $nombres)->get()->keyBy('despacho_nombre');

        return $nombres->map(fn (string $n) => new DespachoPendiente($n, $filas->get($n)));
    }

    /**
     * Casos con instancias seguidas hoy en ese juzgado (nombre normalizado, como en pendientes()).
     * Son los que se revisan por radicado cuando el juzgado no se puede cubrir por su estado.
     *
     * @return list<int> ids de casos, distintos y ordenados
     */
    public function casosDeDespacho(string $despachoNombre): array
    {
        return $this->casosPorDespacho()[DespachoPortal::normalizarNombre($despachoNombre)] ?? [];
    }

    /**
     * Casos con instancias seguidas hoy, por juzgado (nombre normalizado). Una sola consulta.
     *
     * @return array<string, list<int>>
     */
    public function casosPorDespacho(): array
    {
        $out = [];
        DB::table('instancias')
            ->join('seguimiento_radicados', 'seguimiento_radicados.radicado', '=', 'instancias.radicado')
            ->join('seguimientos', function ($j) {
                $j->on('seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
                    ->on('seguimientos.caso_id', '=', 'instancias.caso_id');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->select('id'))
            ->whereNotNull('instancias.despacho_nombre')
            ->distinct()
            ->get(['instancias.caso_id', 'instancias.despacho_nombre'])
            ->each(function ($f) use (&$out) {
                $nombre = DespachoPortal::normalizarNombre($f->despacho_nombre);
                if ($nombre !== '') {
                    $out[$nombre][(int) $f->caso_id] = (int) $f->caso_id;
                }
            });

        return array_map(function (array $ids) {
            sort($ids);

            return array_values($ids);
        }, $out);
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

    /**
     * Radicados seguidos por un seguimiento activo hoy que no caen en ningún juzgado: sin
     * instancia todavía, o con alguna instancia sin nombre de despacho. Se revisan por radicado.
     *
     * @return Collection<int, string> radicados completos, distintos y ordenados
     */
    public function radicadosSinDespacho(): Collection
    {
        return DB::table('seguimiento_radicados')
            ->join('seguimientos', 'seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
            ->leftJoin('instancias', function ($j) {
                $j->on('instancias.caso_id', '=', 'seguimientos.caso_id')
                    ->on('instancias.radicado', '=', 'seguimiento_radicados.radicado');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->select('id'))
            ->get(['seguimiento_radicados.radicado', 'instancias.id as instancia_id', 'instancias.despacho_nombre'])
            ->filter(fn ($f) => $f->instancia_id === null || DespachoPortal::normalizarNombre($f->despacho_nombre) === '')
            ->pluck('radicado')
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * Crea o actualiza la fila aprendida. Omite (y registra) la que choca con otra por la
     * intercalación de la base (mayúsculas/tildes) y nunca pisa una manual.
     *
     * @param  list<string>|null  $alternos
     */
    private function guardar(string $despacho, string $prefijo, ?array $alternos): bool
    {
        try {
            return DB::transaction(function () use ($despacho, $prefijo, $alternos) {
                $fila = DespachoPortal::where('despacho_nombre', $despacho)->lockForUpdate()->first();
                if ($fila !== null && $fila->despacho_nombre !== $despacho) {
                    $this->avisarColision($despacho);

                    return false;
                }
                $fila ??= new DespachoPortal(['despacho_nombre' => $despacho]);
                if ($fila->origen === DespachoPortal::MANUAL) {
                    return false;
                }
                $fila->fill(['prefijo_portal' => $prefijo, 'prefijos_alternos' => $alternos, 'origen' => DespachoPortal::APRENDIDO]);
                if ($fila->isDirty()) {
                    $fila->save();
                }

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $this->avisarColision($despacho);

            return false;
        }
    }

    private function avisarColision(string $despacho): void
    {
        Log::warning('Directorio de despachos: el nombre choca con otra fila por la intercalación; se omite.', ['despacho_nombre' => $despacho]);
    }

    /** @return list<string> nombres de despacho distintos (normalizados) de todas las instancias */
    private function nombresDeDespacho(): array
    {
        return DB::table('instancias')->whereNotNull('despacho_nombre')->distinct()
            ->pluck('despacho_nombre')
            ->map(fn ($n) => DespachoPortal::normalizarNombre($n))
            ->filter(fn (string $n) => $n !== '')
            ->unique()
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
     * "circuito" en el prefijo, solo contra nombres de especialidades que existen únicamente en
     * circuito (ver soloDeCircuito). Civil no: hay civiles municipales.
     *
     * @param  list<string>  $candidatos
     */
    private function porComparador(string $prefijo, array $candidatos): ?string
    {
        $coinciden = array_values(array_filter($candidatos, fn (string $n) => ComparadorDespachos::coincide($n, $prefijo)));
        if ($coinciden === []) {
            $sinCircuito = (string) preg_replace('/\bcircuito\b/u', ' ', $prefijo);
            $coinciden = $sinCircuito === $prefijo ? [] : array_values(array_filter($candidatos,
                fn (string $n) => $this->soloDeCircuito($n) && ComparadorDespachos::coincide($n, $sinCircuito)));
        }

        return count($coinciden) === 1 ? $coinciden[0] : null;
    }

    /** Familia o laboral sin categoría, o penal con ESPECIALIZADO como única categoría. */
    private function soloDeCircuito(string $nombre): bool
    {
        $tokens = ComparadorDespachos::tokens($nombre);
        $categorias = array_values(array_intersect($tokens, ComparadorDespachos::CATEGORIAS));
        if (in_array('FAMILIA', $tokens, true) || in_array('LABORAL', $tokens, true)) {
            return $categorias === [];
        }

        return in_array('PENAL', $tokens, true) && $categorias === ['ESPECIALIZADO'];
    }
}
