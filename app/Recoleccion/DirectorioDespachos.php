<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\CodigoDespacho;
use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Fuentes\Portal\ClientePortal;
use App\Models\DespachoPortal;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Directorio de juzgados en el portal (Plan 2c, Task 2): qué prefijo usa el portal en los
 * títulos de los estados de cada despacho de CPNU, y qué debe cubrir una corrida:
 * - pendientes(): juzgados (nombre de CPNU, normalizado) con instancias seguidas hoy, con su
 *   fila del directorio; los que no tienen prefijo (sinPrefijo()) se revisan por radicado;
 * - radicadosSinDespacho(): radicados seguidos hoy sin instancia o con alguna instancia que no
 *   cae en ningún juzgado (sin nombre ni código vinculado); también se revisan por radicado.
 *
 * Vínculo instancia → juzgado (Task 8): por código (cod_despacho real = despachos_portal.codigo,
 * la fila con prefijo y, entre ellas, la manual o la del estado más reciente) y, si ninguna fila
 * con ese código tiene prefijo, por nombre de CPNU normalizado. Una instancia sin nombre pero con
 * código de una fila del directorio cae en esa fila.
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

        $codigos = $this->codigosPorNombre();
        $candidatos = array_map('strval', array_keys($codigos));
        /** @var array<string, list<array{prefijo: string, fecha: string, n: int}>> $porDespacho */
        $porDespacho = [];
        foreach ($prefijos as $prefijo => $d) {
            $prefijo = (string) $prefijo;
            $frecuente = $this->masFrecuente($d['despachos']);
            $despachos = $frecuente !== null ? [$frecuente] : $this->porComparador($prefijo, $candidatos, $codigos);
            foreach ($despachos as $despacho) {
                $porDespacho[$despacho][] = ['prefijo' => $prefijo, 'fecha' => $d['fecha'], 'n' => $d['n']];
            }
        }

        $aprendidos = 0;
        foreach ($porDespacho as $despacho => $opciones) {
            // Más frecuente en la ventana; empate: más reciente; luego el texto (determinista).
            usort($opciones, fn ($a, $b) => [$b['n'], $b['fecha'], $a['prefijo']] <=> [$a['n'], $a['fecha'], $b['prefijo']]);
            $alternos = array_slice(array_column(array_filter(array_slice($opciones, 1), fn ($o) => $o['n'] > 0), 'prefijo'), 0, self::MAX_ALTERNOS);
            $codigo = count($codigos[$despacho] ?? []) === 1 ? (string) array_key_first($codigos[$despacho]) : null;
            if ($this->guardar((string) $despacho, $opciones[0]['prefijo'], $alternos === [] ? null : array_values($alternos), $codigo)) {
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
        $filas = $this->instanciasSeguidas();
        $clave = $this->resolutor($filas);
        /** @var array<string, array<string, true>> $codigos clave => códigos reales de sus instancias */
        $codigos = [];
        /** @var array<string, array<string, true>> $provisionales clave => códigos provisionales (12 dígitos) */
        $provisionales = [];
        foreach ($filas as $f) {
            $k = $clave($f);
            if ($k === null) {
                continue;
            }
            $codigos[$k] ??= [];
            if (($c = self::codigoReal($f)) !== null) {
                $codigos[$k][$c] = true;
            } elseif ($f->cod_despacho_provisional && CodigoDespacho::valido((string) $f->cod_despacho)) {
                $provisionales[$k][(string) $f->cod_despacho] = true;
            }
        }
        $nombres = collect(array_map('strval', array_keys($codigos)))->sort(fn ($a, $b) => strcmp($a, $b))->values();
        $portal = DespachoPortal::whereIn('despacho_nombre', $nombres)->get()->keyBy('despacho_nombre');

        return $nombres->map(function (string $n) use ($portal, $codigos, $provisionales) {
            $fila = $portal->get($n);
            $codigo = $fila?->codigo ?? (count($codigos[$n]) === 1 ? (string) array_key_first($codigos[$n]) : null);
            $provisional = $codigo === null && count($provisionales[$n] ?? []) === 1 ? (string) array_key_first($provisionales[$n]) : null;

            return new DespachoPendiente($n, $fila, $codigo, $provisional);
        });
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
        $filas = $this->instanciasSeguidas();
        $clave = $this->resolutor($filas);
        $out = [];
        foreach ($filas as $f) {
            $k = $clave($f);
            if ($k !== null) {
                $out[$k][(int) $f->caso_id] = (int) $f->caso_id;
            }
        }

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
        $filas = DB::table('seguimiento_radicados')
            ->join('seguimientos', 'seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
            ->leftJoin('instancias', function ($j) {
                $j->on('instancias.caso_id', '=', 'seguimientos.caso_id')
                    ->on('instancias.radicado', '=', 'seguimiento_radicados.radicado');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->select('id'))
            ->get(['seguimiento_radicados.radicado', 'instancias.id as instancia_id', 'instancias.despacho_nombre',
                'instancias.cod_despacho', 'instancias.cod_despacho_provisional']);
        $clave = $this->resolutor($filas->whereNotNull('instancia_id'));

        return $filas
            ->filter(fn ($f) => $f->instancia_id === null || $clave($f) === null)
            ->pluck('radicado')
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * Prefijos generados desde el catálogo para los juzgados seguidos sin prefijo (Task 8; ver
     * GeneradorPrefijos). $hasta: hora límite; $maxBusquedas: tope de búsquedas de la corrida.
     *
     * @return array<string, int|bool>
     */
    public function generarPrefijos(ClientePortal $portal, int $limite, ?Carbon $hasta = null, ?int $maxBusquedas = null): array
    {
        return (new GeneradorPrefijos($this))->generar($portal, $limite, $hasta, $maxBusquedas);
    }

    /**
     * Crea o actualiza la fila aprendida. Omite (y registra) la que choca con otra por la
     * intercalación de la base (mayúsculas/tildes) y nunca pisa una manual.
     *
     * @param  list<string>|null  $alternos
     * @param  ?string  $codigo  código real único de las instancias con ese nombre (no pisa uno conocido)
     */
    private function guardar(string $despacho, string $prefijo, ?array $alternos, ?string $codigo = null): bool
    {
        try {
            return DB::transaction(function () use ($despacho, $prefijo, $alternos, $codigo) {
                $fila = DespachoPortal::where('despacho_nombre', $despacho)->lockForUpdate()->first();
                if ($fila !== null && $fila->despacho_nombre !== $despacho) {
                    $this->avisarColision($despacho);

                    return false;
                }
                $fila ??= new DespachoPortal(['despacho_nombre' => $despacho]);
                if ($fila->origen === DespachoPortal::MANUAL) {
                    return false;
                }
                $fila->fill(['prefijo_portal' => $prefijo, 'prefijos_alternos' => $alternos, 'origen' => DespachoPortal::APRENDIDO,
                    'sin_prefijo_posible' => false, 'sin_prefijo_motivo' => null, 'sin_prefijo_posible_at' => null]);
                $fila->codigo ??= $codigo;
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

    /**
     * Nombres de despacho distintos (normalizados) de TODAS las instancias, con los códigos reales
     * (no provisionales, 12 dígitos) que traen sus instancias.
     *
     * @return array<string, array<string, true>>
     */
    private function codigosPorNombre(): array
    {
        $out = [];
        DB::table('instancias')->whereNotNull('despacho_nombre')->distinct()
            ->get(['despacho_nombre', 'cod_despacho', 'cod_despacho_provisional'])
            ->each(function ($f) use (&$out) {
                $nombre = DespachoPortal::normalizarNombre($f->despacho_nombre);
                if ($nombre === '') {
                    return;
                }
                $out[$nombre] ??= [];
                if (($c = self::codigoReal($f)) !== null) {
                    $out[$nombre][$c] = true;
                }
            });

        return $out;
    }

    /**
     * Instancias seguidas por un seguimiento activo hoy (una fila por instancia) más las del
     * juzgado confirmado (juzgadosConfirmados()).
     *
     * @return Collection<int, object>
     */
    private function instanciasSeguidas(): Collection
    {
        return DB::table('instancias')
            ->join('seguimiento_radicados', 'seguimiento_radicados.radicado', '=', 'instancias.radicado')
            ->join('seguimientos', function ($j) {
                $j->on('seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
                    ->on('seguimientos.caso_id', '=', 'instancias.caso_id');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->select('id'))
            ->distinct()
            ->get(['instancias.id', 'instancias.caso_id', 'instancias.despacho_nombre', 'instancias.cod_despacho', 'instancias.cod_despacho_provisional'])
            ->concat($this->juzgadosConfirmados())
            ->values();
    }

    /**
     * Juzgado actual confirmado al registrar el caso (Task 9), para los casos que por sí solos no
     * caen en ningún juzgado: con un radicado seguido aún sin instancia (CPNU no ha respondido) o
     * con una instancia sin nombre de despacho ni código real (privada). Por cada uno, una fila
     * sin id ni nombre con el código confirmado como real: el caso cae en la fila del directorio
     * de ese código, si existe. Esos radicados siguen además en radicadosSinDespacho(). Solo
     * confirmaciones vigentes y unánimes (Seguimiento::codigosConfirmados). Tres consultas.
     *
     * @return Collection<int, object>
     */
    private function juzgadosConfirmados(): Collection
    {
        $filas = DB::table('seguimiento_radicados')
            ->join('seguimientos', 'seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
            ->leftJoin('instancias', function ($j) {
                $j->on('instancias.caso_id', '=', 'seguimientos.caso_id')
                    ->on('instancias.radicado', '=', 'seguimiento_radicados.radicado');
            })
            ->whereIn('seguimientos.id', Seguimiento::sinAislamiento()->activoHoy()->whereNotNull('cod_despacho_confirmado')->select('id'))
            ->get(['seguimientos.caso_id', 'instancias.id as instancia_id',
                'instancias.despacho_nombre', 'instancias.cod_despacho', 'instancias.cod_despacho_provisional']);

        $sinJuzgado = [];
        foreach ($filas as $f) {
            if ($f->instancia_id === null || (DespachoPortal::normalizarNombre($f->despacho_nombre) === '' && self::codigoReal($f) === null)) {
                $sinJuzgado[(int) $f->caso_id] = true;
            }
        }

        $out = collect();
        foreach (Seguimiento::codigosConfirmados(array_keys($sinJuzgado)) as $caso => $codigo) {
            if (CodigoDespacho::valido($codigo)) {
                $out->push((object) ['id' => null, 'caso_id' => $caso, 'despacho_nombre' => null,
                    'cod_despacho' => $codigo, 'cod_despacho_provisional' => false]);
            }
        }

        return $out;
    }

    /**
     * Clave del juzgado de cada instancia (despacho_nombre de su fila del directorio, o su nombre
     * de CPNU normalizado), o null si no cae en ninguno. Primero por código: la fila preferida de
     * ese código, si tiene prefijo (o si la instancia no tiene nombre); si no, por nombre.
     *
     * @param  Collection<int, object>  $filas  con cod_despacho, cod_despacho_provisional y despacho_nombre
     * @return Closure(object): ?string
     */
    private function resolutor(Collection $filas): Closure
    {
        $codigos = $filas->map(fn ($f) => self::codigoReal($f))->filter()->unique()->values();
        $porCodigo = $codigos->isEmpty() ? collect() : DespachoPortal::whereIn('codigo', $codigos->all())->get()
            ->groupBy('codigo')
            ->map(fn (Collection $g) => $g->sort(fn (DespachoPortal $a, DespachoPortal $b) => self::orden($a) <=> self::orden($b))->first());

        return function (object $f) use ($porCodigo): ?string {
            $nombre = DespachoPortal::normalizarNombre($f->despacho_nombre ?? null);
            $codigo = self::codigoReal($f);
            /** @var ?DespachoPortal $fila */
            $fila = $codigo === null ? null : $porCodigo->get($codigo);
            if ($fila !== null && (trim((string) $fila->prefijo_portal) !== '' || $nombre === '')) {
                return $fila->despacho_nombre;
            }

            return $nombre === '' ? null : $nombre;
        };
    }

    /** Orden de preferencia entre filas del mismo código: con prefijo, manual, estado más reciente, id. */
    private static function orden(DespachoPortal $f): array
    {
        return [
            trim((string) $f->prefijo_portal) === '' ? 1 : 0,
            $f->origen === DespachoPortal::MANUAL ? 0 : 1,
            -(int) ($f->ultimo_estado_fecha?->format('Ymd') ?? 0),
            (int) $f->id,
        ];
    }

    /** cod_despacho real (12 dígitos, no provisional) de una fila de instancias, o null. */
    public static function codigoReal(object $f): ?string
    {
        $codigo = (string) ($f->cod_despacho ?? '');

        return ! ($f->cod_despacho_provisional ?? false) && CodigoDespacho::valido($codigo) ? $codigo : null;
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
     * Nombres de CPNU del juzgado del prefijo (uno, o varios si son formas del mismo juzgado), o []
     * (ninguno, o ambiguo).
     *
     * El portal siempre da la categoría ("juzgado de circuito - familia 009 ...") y CPNU a veces
     * no ("JUZGADO 009 DE FAMILIA DE ..."). Primero tal cual; además, sin "circuito" en el prefijo,
     * solo contra nombres de especialidades que existen únicamente en circuito (ver soloDeCircuito;
     * civil no: hay civiles municipales). La pasada estricta manda: lo del reintento solo se suma
     * si es el mismo juzgado (mismoJuzgado). Sin estricta, el reintento debe dar un solo juzgado.
     *
     * Causa del caso "familia 009" (2026-11-26): CPNU escribe a veces el mismo juzgado con dos
     * nombres ("DE ORALIDAD", "DEL CIRCUITO"); antes eran dos candidatos → ambiguo → ninguno, o la
     * estricta encontraba solo el largo y el corto quedaba sin prefijo.
     *
     * @param  list<string>  $candidatos
     * @param  array<string, array<string, true>>  $codigos  nombre => códigos reales
     * @return list<string>
     */
    private function porComparador(string $prefijo, array $candidatos, array $codigos): array
    {
        $estrictos = array_values(array_filter($candidatos, fn (string $n) => ComparadorDespachos::coincide($n, $prefijo)));
        $sinCircuito = (string) preg_replace('/\bcircuito\b/u', ' ', $prefijo);
        $flojos = $sinCircuito === $prefijo ? [] : array_values(array_filter($candidatos,
            fn (string $n) => ! in_array($n, $estrictos, true) && $this->soloDeCircuito($n) && ComparadorDespachos::coincide($n, $sinCircuito)));

        if ($estrictos === []) {
            return $this->mismoJuzgado($flojos, $codigos) ? $flojos : [];
        }
        if (! $this->mismoJuzgado($estrictos, $codigos)) {
            return [];
        }
        foreach ($flojos as $n) {
            if ($this->mismoJuzgado([...$estrictos, $n], $codigos)) {
                $estrictos[] = $n;
            }
        }

        return $estrictos;
    }

    /**
     * ¿Son estos nombres de CPNU el mismo juzgado? Uno solo, siempre. Varios: al menos uno con
     * código, todos los que tienen código con el MISMO y único código, y los que no tienen código
     * con los mismos tokens (sin "circuito") que uno con código. Ante la duda, no.
     *
     * @param  list<string>  $nombres
     * @param  array<string, array<string, true>>  $codigos
     */
    private function mismoJuzgado(array $nombres, array $codigos): bool
    {
        if (count($nombres) <= 1) {
            return $nombres !== [];
        }
        $codigo = null;
        $firmas = [];
        $sinCodigo = [];
        foreach ($nombres as $n) {
            $suyos = array_keys($codigos[$n] ?? []);
            if ($suyos === []) {
                $sinCodigo[] = $n;

                continue;
            }
            if (count($suyos) > 1 || ($codigo !== null && $codigo !== (string) $suyos[0])) {
                return false;
            }
            $codigo = (string) $suyos[0];
            $firmas[self::firma($n)] = true;
        }
        if ($codigo === null) {
            return false;
        }
        foreach ($sinCodigo as $n) {
            if (! isset($firmas[self::firma($n)])) {
                return false;
            }
        }

        return true;
    }

    /** Tokens significativos distintos y ordenados, sin "circuito". */
    private static function firma(string $nombre): string
    {
        $t = array_values(array_unique(array_diff(ComparadorDespachos::tokens($nombre), ['CIRCUITO'])));
        sort($t);

        return implode(' ', $t);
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
