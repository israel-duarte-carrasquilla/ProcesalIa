<?php

namespace App\Recoleccion;

use App\Dominio\Calendario\CalendarioHabil;
use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Models\CatalogoDespacho;
use App\Models\DespachoPortal;
use App\Models\IncidenteFuente;
use App\Models\Seguimiento;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Prefijos generados desde el catálogo (Plan 2c, Task 8) para los juzgados seguidos sin prefijo.
 *
 * Qué juzgados: los de DirectorioDespachos::sinPrefijo() con código (real, o el provisional si el
 * nombre del catálogo coincide con el de CPNU), salvo los sin_prefijo_posible; primero los nunca
 * intentados y luego el intento más viejo (los que tienen despacho en el catálogo antes que los
 * que no), hasta $limite. Uno con FALLOS_MAX fallos seguidos se reintenta solo si su último intento
 * tiene una semana.
 *
 * Qué candidatos (PrefijoEstado::generar sobre el catálogo ACTIVO): se descarta el que otro
 * código del catálogo también produce (municipios repetidos entre departamentos: La Unión,
 * Rionegro...) y el que ya tiene otra fila del directorio de otro código (o sin código), como
 * principal o alterno. Nunca se adivina.
 *
 * Confirmación: primero la frase exacta sin fecha "<candidato>" (solo la primera página, una
 * búsqueda por candidato: encuentra estados de cualquier fecha); de respaldo, solo si esa no trajo
 * nada, "<candidato>_DD-MM-AAAA" de los últimos DIAS_RESPALDO días hábiles. El primer resultado cuyo título da ese mismo prefijo y
 * cuyo "subido por" no contradice al juzgado (nombra un despacho con otro número u otra
 * especialidad) lo confirma: origen=generado.
 *
 * Carga: con un incidente del portal abierto no busca (se revisa antes de cada juzgado); se
 * detiene a la hora $hasta o tras $maxBusquedas búsquedas (el juzgado a medio probar queda como
 * no intentado). Una falla de la búsqueda cuenta como intento fallido del juzgado y la corrida
 * sigue con el siguiente; tras ERRORES_SEGUIDOS_MAX fallas seguidas se detiene.
 *
 * Sin confirmación: si las publicaciones de sus casos traen estados titulados sin el nombre del
 * juzgado, queda sin_prefijo_posible (sus casos van por radicado en cada corrida).
 */
final class GeneradorPrefijos
{
    /** Días hábiles de las búsquedas con fecha, de respaldo de la búsqueda sin fecha. */
    public const DIAS_RESPALDO = 3;

    public const DIAS_ESPERA_TRAS_FALLOS = 7;

    /** Fallas seguidas de la búsqueda (juzgados distintos) tras las que se detiene la corrida. */
    public const ERRORES_SEGUIDOS_MAX = 3;

    /** @var array<string, list<string>>|null candidato => códigos del catálogo activo que lo producen */
    private ?array $indice = null;

    /** @var array{entidad: array<string, string>, especialidad: array<string, string>}|null */
    private ?array $nombres = null;

    public function __construct(private readonly DirectorioDespachos $directorio) {}

    /**
     * @return array{juzgados: int, generados: int, sin_prefijo_posible: int, sin_candidatos: int, ambiguos: int, busquedas: int, pausa: bool, error: bool, presupuesto: bool}
     */
    public function generar(ClientePortal $portal, int $limite, ?Carbon $hasta = null, ?int $maxBusquedas = null): array
    {
        $r = ['juzgados' => 0, 'generados' => 0, 'sin_prefijo_posible' => 0, 'sin_candidatos' => 0, 'ambiguos' => 0,
            'busquedas' => 0, 'pausa' => false, 'error' => false, 'presupuesto' => false];
        $maxBusquedas ??= (int) config('fuentes.catalogo.generar_prefijos_max_busquedas', 300);
        if ($this->portalEnPausa()) {
            $r['pausa'] = true;

            return $r;
        }
        $fallosMax = max(1, (int) config('fuentes.catalogo.generar_prefijos_fallos_max', 3));
        $espera = now()->subDays(self::DIAS_ESPERA_TRAS_FALLOS);
        $pendientes = $this->directorio->sinPrefijo()
            ->concat($this->pendientesConfirmados())
            ->unique(fn (DespachoPendiente $d) => mb_strtolower($d->despacho_nombre)) // el de instancias primero
            ->reject(fn (DespachoPendiente $d) => (bool) $d->portal?->sin_prefijo_posible)
            ->filter(fn (DespachoPendiente $d) => (int) $d->portal?->prefijo_generado_fallos < $fallosMax
                || $d->portal->prefijo_generado_intento_at === null || $d->portal->prefijo_generado_intento_at->lte($espera))
            // Por el último intento, contado o no (una caída no cuenta, pero sí rota la cola): nunca
            // probados primero.
            ->values();
        if ($pendientes->isEmpty()) {
            return $r;
        }
        $codigos = $pendientes->map(fn (DespachoPendiente $d) => $d->codigo ?? $d->codigoProvisional)->filter()->unique()->all();
        $catalogo = CatalogoDespacho::where('activo', true)->whereIn('codigo', $codigos)->get()->keyBy('codigo');
        // Sin despacho en el catálogo no hay candidatos: van al final (no gastan el límite).
        $pendientes = $pendientes
            ->sortBy(fn (DespachoPendiente $d) => [$catalogo->has((string) ($d->codigo ?? $d->codigoProvisional)) ? 0 : 1,
                max($d->portal?->prefijo_generado_intento_at?->getTimestamp() ?? 0,
                    (int) Cache::get(self::claveProbado($d->despacho_nombre), 0)), $d->despacho_nombre])
            ->take(max(0, $limite))
            ->values();
        $ocupados = $this->prefijosOcupados();
        $dias = $this->ultimosHabiles(self::DIAS_RESPALDO);
        $erroresSeguidos = 0;
        /** @var list<array{0: DespachoPendiente, 1: DespachoPortal}> $fallidos fallas seguidas aún sin guardar */
        $fallidos = [];

        foreach ($pendientes as $d) {
            if ($r['juzgados'] > 0 && $this->portalEnPausa()) {
                $r['pausa'] = true;
                $fallidos = []; // el portal cayó: esas fallas no son de los juzgados

                break;
            }
            $r['juzgados']++;
            $fila = $this->filaDe($d);
            [$cat, $candidatos, $ambiguos] = $this->candidatosDe($d, $catalogo, $ocupados, $fila);
            $r['ambiguos'] += $ambiguos;
            if ($candidatos === []) {
                $r['sin_candidatos']++;
            }
            // Primero una búsqueda sin fecha por candidato. El respaldo con fecha, solo para el
            // candidato cuya búsqueda sin fecha no trajo nada: si trajo archivos y ninguno da el
            // prefijo, el juzgado no titula así (p. ej. sube un PDF por auto).
            $consultas = array_map(fn (string $c) => [$c, '"'.$c.'"', true], $candidatos);
            $confirmado = null;
            $fallo = false;
            try {
                for ($i = 0; $i < count($consultas); $i++) {
                    [$candidato, $consulta, $sinFecha] = $consultas[$i];
                    if ($r['busquedas'] >= $maxBusquedas || ($hasta !== null && now()->gte($hasta))) {
                        $r['presupuesto'] = true;
                        $r['juzgados']--; // a medio probar: queda como no intentado
                        $this->guardarFallidos($fallidos);

                        return $r;
                    }
                    $r['busquedas']++;
                    $resultados = $sinFecha ? $portal->buscarPrimeraPagina($consulta) : $portal->buscar($consulta);
                    foreach ($resultados as $res) {
                        if ((PrefijoEstado::deTitulo($res->titulo)['prefijo'] ?? null) === $candidato && ! $this->contradice($res, $cat)) {
                            $confirmado = $candidato;

                            break 2;
                        }
                    }
                    if ($sinFecha && $resultados === []) {
                        foreach ($dias as $dia) {
                            $consultas[] = [$candidato, PrefijoEstado::consulta($candidato, $dia), false];
                        }
                    }
                }
            } catch (ErrorFuente $e) {
                // Se registra como intento fallido (cuenta para la espera tras fallos): una búsqueda
                // que siempre falla no encabeza la cola cada día. Se sigue con el siguiente juzgado.
                Log::warning('Generar prefijos: falló la búsqueda del portal; se registra el intento y se sigue.', [
                    'despacho_nombre' => $d->despacho_nombre, 'tipo' => $e->tipo, 'mensaje' => $e->getMessage()]);
                $r['error'] = true;
                $fallo = true;
            }
            $erroresSeguidos = $fallo ? $erroresSeguidos + 1 : 0;
            Cache::put(self::claveProbado($d->despacho_nombre), now()->getTimestamp(), now()->addDays(60));

            $fila->prefijo_generado_intento_at = now();
            if ($confirmado !== null) {
                $fila->fill(['prefijo_portal' => $confirmado, 'origen' => DespachoPortal::GENERADO, 'prefijo_generado_fallos' => 0,
                    'sin_prefijo_posible' => false, 'sin_prefijo_motivo' => null, 'sin_prefijo_posible_at' => null]);
                $r['generados']++;
            } else {
                $fila->prefijo_generado_fallos = (int) $fila->prefijo_generado_fallos + 1;
                if (! $fallo && $this->titulaSinNombre($d)) {
                    $fila->fill(['sin_prefijo_posible' => true, 'sin_prefijo_motivo' => DespachoPortal::TITULOS_SIN_NOMBRE, 'sin_prefijo_posible_at' => now()]);
                    $r['sin_prefijo_posible']++;
                }
            }
            if ($fallo) {
                // Se guarda (cuenta para la espera tras fallos) solo si no resulta ser una caída
                // del portal: ERRORES_SEGUIDOS_MAX fallas seguidas no cuentan para ningún juzgado.
                $fallidos[] = [$d, $fila];
                if ($erroresSeguidos >= self::ERRORES_SEGUIDOS_MAX) {
                    Log::warning('Generar prefijos: varias fallas seguidas de la búsqueda (¿portal caído?); se detiene sin contarlas.');

                    return $r;
                }

                continue;
            }
            $this->guardarFallidos($fallidos);
            $fallidos = [];
            $fila = $this->guardarIntento($d, $fila);
            if ($confirmado !== null) {
                $ocupados[$confirmado][] = ['id' => $fila->id, 'codigo' => $fila->codigo];
            }
        }
        $this->guardarFallidos($fallidos);

        return $r;
    }

    /** @param  list<array{0: DespachoPendiente, 1: DespachoPortal}>  $fallidos */
    private function guardarFallidos(array $fallidos): void
    {
        foreach ($fallidos as [$d, $fila]) {
            $this->guardarIntento($d, $fila);
        }
    }

    /**
     * Guarda el intento. Un juzgado que solo viene de un código confirmado (sin fila) crea su fila
     * únicamente con un prefijo confirmado; si no, su intento queda en la caché.
     */
    private function guardarIntento(DespachoPendiente $d, DespachoPortal $fila): DespachoPortal
    {
        if (! $d->soloConfirmado) {
            $this->guardar($fila);

            return $fila;
        }
        if (trim((string) $fila->prefijo_portal) === '') {
            Cache::put(self::claveIntentoConfirmado((string) $d->codigo), [
                'at' => $fila->prefijo_generado_intento_at?->getTimestamp(), 'fallos' => (int) $fila->prefijo_generado_fallos,
            ], now()->addDays(60));

            return $fila;
        }
        Cache::forget(self::claveIntentoConfirmado((string) $d->codigo));

        return $this->crearFilaConfirmada($fila);
    }

    /** Último intento de un juzgado, aunque no cuente para la espera tras fallos (caída del portal). */
    private static function claveProbado(string $despachoNombre): string
    {
        return 'generar-prefijos:probado:'.md5(mb_strtolower($despachoNombre));
    }

    private static function claveIntentoConfirmado(string $codigo): string
    {
        return 'generar-prefijos:confirmado:'.$codigo;
    }

    /**
     * Juzgados con casos seguidos cuyo juzgado actual confirmado (vigente y unánime:
     * Seguimiento::codigosConfirmados) no tiene fila en el directorio, con el nombre del catálogo
     * activo. Su fila del directorio (sin guardar) lleva el último intento de la caché.
     *
     * @return Collection<int, DespachoPendiente>
     */
    private function pendientesConfirmados(): Collection
    {
        $casos = Seguimiento::sinAislamiento()->activoHoy()->whereNotNull('cod_despacho_confirmado')->distinct()->pluck('caso_id')
            ->map(fn ($id) => (int) $id)->all();
        $codigos = array_values(array_unique(Seguimiento::codigosConfirmados($casos)));
        if ($codigos === []) {
            return collect();
        }
        $conFila = DespachoPortal::whereIn('codigo', $codigos)->pluck('codigo')->map(fn ($c) => (string) $c)->all();
        $faltan = array_values(array_diff($codigos, $conFila));
        if ($faltan === []) {
            return collect();
        }

        return CatalogoDespacho::where('activo', true)->whereIn('codigo', $faltan)->orderBy('codigo')->get()
            ->map(function (CatalogoDespacho $c) {
                $intento = Cache::get(self::claveIntentoConfirmado((string) $c->codigo));
                $fila = new DespachoPortal(['despacho_nombre' => DespachoPortal::normalizarNombre($c->nombre), 'codigo' => (string) $c->codigo]);
                $fila->prefijo_generado_intento_at = isset($intento['at']) ? Carbon::createFromTimestamp($intento['at']) : null;
                $fila->prefijo_generado_fallos = (int) ($intento['fallos'] ?? 0);

                return new DespachoPendiente($fila->despacho_nombre, $fila, (string) $c->codigo, soloConfirmado: true);
            })
            ->filter(fn (DespachoPendiente $d) => $d->despacho_nombre !== '')
            ->values();
    }

    /**
     * Crea la fila de un juzgado confirmado con su prefijo. Si el nombre del catálogo ya es el de
     * otra fila (tal cual o por la intercalación de la base: mayúsculas, tildes): sin código o con
     * el mismo, esa fila recibe el prefijo y el código (salvo una manual con prefijo); con otro
     * código, la nueva lleva el nombre con su código entre corchetes.
     */
    private function crearFilaConfirmada(DespachoPortal $nueva): DespachoPortal
    {
        $codigo = (string) $nueva->codigo;
        $existente = DespachoPortal::where('despacho_nombre', $nueva->despacho_nombre)->first();
        if ($existente !== null && ($existente->codigo === null || $existente->codigo === $codigo)) {
            if ($existente->origen === DespachoPortal::MANUAL && trim((string) $existente->prefijo_portal) !== '') {
                return $existente;
            }
            $existente->fill($nueva->only(['prefijo_portal', 'origen', 'prefijo_generado_fallos', 'prefijo_generado_intento_at',
                'sin_prefijo_posible', 'sin_prefijo_motivo', 'sin_prefijo_posible_at']));
            $existente->codigo = $codigo;
            $existente->save();

            return $existente;
        }
        if ($existente !== null) {
            $nueva->despacho_nombre = mb_substr($nueva->despacho_nombre, 0, 240).' ['.$codigo.']';
        }
        try {
            $nueva->save();
        } catch (UniqueConstraintViolationException) {
            // Choque por intercalación que la consulta no vio: se distingue por el código.
            $nueva->despacho_nombre = mb_substr($nueva->despacho_nombre, 0, 240).' ['.$codigo.']';
            $nueva->save();
        }

        return $nueva;
    }

    /**
     * Despacho del catálogo y candidatos utilizables (no ambiguos ni de otra fila).
     *
     * @param  Collection<string, CatalogoDespacho>  $catalogo
     * @param  array<string, list<array{id: ?int, codigo: ?string}>>  $ocupados
     * @return array{0: ?CatalogoDespacho, 1: list<string>, 2: int}
     */
    private function candidatosDe(DespachoPendiente $d, Collection $catalogo, array $ocupados, DespachoPortal $fila): array
    {
        $codigo = $d->codigo ?? $d->codigoProvisional;
        $cat = $codigo === null ? null : $catalogo->get($codigo);
        if ($cat === null) {
            return [null, [], 0];
        }
        // Código provisional (juzgado de radicación): solo si es el juzgado que CPNU nombra.
        if ($d->codigo === null && ! ComparadorDespachos::coincide($d->despacho_nombre, (string) $cat->nombre)
            && ! ComparadorDespachos::coincide((string) $cat->nombre, $d->despacho_nombre)) {
            return [$cat, [], 0];
        }
        $indice = $this->indice();
        $ambiguos = 0;
        $out = [];
        foreach (PrefijoEstado::generar($this->conNombres($cat)) as $c) {
            $deOtroCodigo = array_diff($indice[$c] ?? [], [$codigo]) !== [];
            $deOtraFila = false;
            foreach ($ocupados[$c] ?? [] as $o) {
                if ($o['id'] !== $fila->id && ($o['codigo'] === null || $o['codigo'] !== $codigo)) {
                    $deOtraFila = true;
                }
            }
            if ($deOtroCodigo || $deOtraFila) {
                $ambiguos++;

                continue;
            }
            $out[] = $c;
        }

        return [$cat, $out, $ambiguos];
    }

    /**
     * ¿El "subido por" del resultado nombra OTRO despacho? Solo si nombra un despacho (JUZGADO,
     * TRIBUNAL, CORTE) y trae un número distinto del del juzgado o una especialidad que su nombre
     * no tiene. Ante cualquier otra cosa (un funcionario, nada), no contradice.
     */
    private function contradice(ResultadoPortal $res, ?CatalogoDespacho $cat): bool
    {
        $tokens = ComparadorDespachos::tokens((string) $res->subidaPor);
        if ($cat === null || array_intersect($tokens, ComparadorDespachos::ENCABEZADOS) === []) {
            return false;
        }
        $numero = (string) (int) $cat->numero;
        $numeros = array_filter($tokens, 'ctype_digit');
        if ($numeros !== [] && ! in_array($numero, $numeros, true)) {
            return true;
        }
        $suyas = ComparadorDespachos::tokens($cat->nombre.' '.$cat->especialidad);
        $especialidades = array_intersect($tokens, ComparadorDespachos::ESPECIALIDADES);

        return array_diff($especialidades, $suyas) !== [];
    }

    /** @return array<string, list<string>> candidato => códigos del catálogo activo que lo producen */
    private function indice(): array
    {
        if ($this->indice !== null) {
            return $this->indice;
        }
        $indice = [];
        CatalogoDespacho::where('activo', true)->orderBy('id')
            ->chunk(1000, function (Collection $filas) use (&$indice) {
                foreach ($filas as $f) {
                    foreach (PrefijoEstado::generar($this->conNombres($f)) as $c) {
                        $indice[$c][$f->codigo] = true;
                    }
                }
            });

        return $this->indice = array_map(fn (array $cods) => array_map('strval', array_keys($cods)), $indice);
    }

    /** @return array<string, list<array{id: ?int, codigo: ?string}>> prefijo (principal o alterno) => filas que lo tienen */
    private function prefijosOcupados(): array
    {
        $out = [];
        DespachoPortal::query()->where(fn ($q) => $q->whereNotNull('prefijo_portal')->orWhereNotNull('prefijos_alternos'))
            ->get(['id', 'codigo', 'prefijo_portal', 'prefijos_alternos'])
            ->each(function (DespachoPortal $f) use (&$out) {
                foreach (array_merge([(string) $f->prefijo_portal], (array) $f->prefijos_alternos) as $p) {
                    if (is_string($p) && trim($p) !== '') {
                        $out[$p][] = ['id' => (int) $f->id, 'codigo' => $f->codigo];
                    }
                }
            });

        return $out;
    }

    /** Entidad y especialidad sin nombre: las de otro despacho del catálogo con el mismo código. */
    private function conNombres(CatalogoDespacho $cat): CatalogoDespacho
    {
        if ($this->nombres === null) {
            $this->nombres = ['entidad' => [], 'especialidad' => []];
            foreach (['entidad', 'especialidad'] as $campo) {
                $this->nombres[$campo] = CatalogoDespacho::whereNotNull($campo)->distinct()
                    ->pluck($campo, $campo.'_codigo')->map(fn ($v) => (string) $v)->all();
            }
        }
        foreach (['entidad', 'especialidad'] as $campo) {
            if (trim((string) $cat->{$campo}) === '') {
                $cat->{$campo} = $this->nombres[$campo][(string) $cat->{$campo.'_codigo'}] ?? null;
            }
        }

        return $cat;
    }

    /** Fila del directorio del juzgado (nueva si no tiene); el código solo si es real. */
    private function filaDe(DespachoPendiente $d): DespachoPortal
    {
        $fila = $d->portal ?? DespachoPortal::where('despacho_nombre', $d->despacho_nombre)->first() ?? new DespachoPortal(['despacho_nombre' => $d->despacho_nombre]);
        $fila->codigo ??= $d->codigo;

        return $fila;
    }

    private function guardar(DespachoPortal $fila): void
    {
        if ($fila->origen === DespachoPortal::MANUAL && $fila->isDirty('prefijo_portal')) {
            return; // nunca se pisa una manual
        }
        try {
            $fila->save();
        } catch (UniqueConstraintViolationException) {
            Log::warning('Generar prefijos: el nombre choca con otra fila por la intercalación; se omite.', ['despacho_nombre' => $fila->despacho_nombre]);
        }
    }

    private function portalEnPausa(): bool
    {
        return in_array('portal', IncidenteFuente::fuentesCaidas(), true);
    }

    /**
     * ¿Las publicaciones de los casos de este juzgado (sin instancia asignada o asignadas a una
     * instancia de este juzgado) traen estados titulados sin el nombre del juzgado?
     */
    private function titulaSinNombre(DespachoPendiente $d): bool
    {
        $casos = $this->directorio->casosDeDespacho($d->despacho_nombre);
        if ($casos === []) {
            return false;
        }
        $titulos = DB::table('caso_publicacion')
            ->join('publicaciones', 'publicaciones.id', '=', 'caso_publicacion.publicacion_id')
            ->leftJoin('instancias', 'instancias.id', '=', 'caso_publicacion.instancia_id')
            ->whereIn('caso_publicacion.caso_id', $casos)
            ->get(['publicaciones.titulo', 'caso_publicacion.instancia_id', 'instancias.despacho_nombre', 'instancias.cod_despacho', 'instancias.cod_despacho_provisional']);
        foreach ($titulos as $t) {
            $delJuzgado = $t->instancia_id === null
                || DespachoPortal::normalizarNombre($t->despacho_nombre) === $d->despacho_nombre
                || ($d->codigo !== null && DirectorioDespachos::codigoReal($t) === $d->codigo);
            if ($delJuzgado && PrefijoEstado::sinNombreDeJuzgado((string) $t->titulo)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<Carbon> los últimos $n días hábiles hasta hoy (Bogotá), del más reciente al más viejo */
    private function ultimosHabiles(int $n): array
    {
        $calendario = new CalendarioHabil;
        $zona = (string) config('app.display_timezone');
        $d = now($zona)->startOfDay();
        if (! $calendario->esHabil($d)) {
            $d = Carbon::instance($calendario->anteriorHabil($d))->setTimezone($zona);
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $d->copy();
            $d = Carbon::instance($calendario->anteriorHabil($d))->setTimezone($zona);
        }

        return $out;
    }
}
