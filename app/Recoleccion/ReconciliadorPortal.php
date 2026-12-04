<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Dominio\Radicado;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ParserPortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recolección de Publicaciones Procesales para un caso (spec 6.4): publicaciones (hechos
 * globales del PDF), su fila de caso_publicacion con la instancia asignada (o por_revisar) y la
 * url del PDF, con tope de vistas por radicado y corrida y reintento con espera.
 */
final class ReconciliadorPortal
{
    /**
     * caso_publicacion.asignacion_regla: de dónde salió la instancia. RegistradorEstado revisa con
     * el encabezado del estado las de radicado_exacto; nunca toca estado_pdf, cpnu ni manual.
     */
    public const REGLA_NOMBRE = 'nombre';

    public const REGLA_RADICADO_EXACTO = 'radicado_exacto';

    public const REGLA_ESTADO_PDF = 'estado_pdf';

    public const REGLA_CPNU = 'cpnu';

    public const REGLA_MANUAL = 'manual';

    /** Vistas del portal (url del PDF) que aún se pueden pedir para el radicado en curso. */
    private int $cupoVistas = 0;

    public function __construct(
        private readonly BandejaSalida $bandeja,
        private readonly ParserPortal $parser,
        private readonly CoincidenciaEstado $coincidencia = new CoincidenciaEstado,
    ) {}

    /** Publicaciones de un radicado: búsqueda, PDF (con tope de vistas) y caso_publicacion. */
    public function radicado(Caso $caso, string $radicado, ClientePortal $portal, ResultadoRecoleccion $r, bool $cargaInicial = false): void
    {
        try {
            $resultados = $portal->buscar($radicado);
        } catch (ErrorFuente $e) {
            $r->error('portal', $e->tipo, "{$radicado}: {$e->getMessage()}");
            if ($e->esFallaDeFuente()) {
                $r->reintentar['portal'] = true;
            }

            return;
        }

        // Identidad: ResultadoPortal::clave() ("f:{fileEntryId}" documento, "a:{assetEntryId}" contenido web).
        $existentes = $this->publicacionesExistentes($resultados);
        $enCaso = array_flip(DB::table('caso_publicacion')->where('caso_id', $caso->id)
            ->whereIn('publicacion_id', $existentes->pluck('id'))->pluck('publicacion_id')->map(fn ($id) => (int) $id)->all());

        // 1. Consultar la fuente: PDF de las publicaciones nuevas y reintento con espera de las que
        //    quedaron sin él, hasta el tope de vistas por corrida.
        $this->cupoVistas = max(0, (int) config('fuentes.recoleccion.max_vistas_por_corrida', 20));
        $nuevas = [];
        $pdfs = [];
        $diferidas = [];
        $reintentos = [];
        $paraCaso = [];
        foreach ($resultados as $res) {
            $clave = $res->clave();
            $existente = $existentes->get($clave);
            if ($existente === null && ! isset($nuevas[$clave])) {
                $nuevas[$clave] = $res;
                if ($res->esContenidoWeb) {
                    // Sin PDF: nunca se pide la vista (se enlaza url_vista).
                    $pdfs[$clave] = null;
                } elseif ($this->cupoVistas > 0) {
                    $this->cupoVistas--;
                    $pdfs[$clave] = $this->pedirPdf($portal, $res, $r);
                } else {
                    $pdfs[$clave] = null;
                    $diferidas[$clave] = true;
                }
            } elseif ($existente !== null && ! isset($reintentos[$existente->id]) && $this->cupoVistas > 0 && $this->tocaReintentarPdf($existente)) {
                $this->cupoVistas--;
                $reintentos[$existente->id] = $this->pedirPdf($portal, $res, $r);
            }
            if ($existente === null || ! isset($enCaso[$existente->id])) {
                $paraCaso[$clave] = $res;
            }
        }

        if ($paraCaso === [] && $reintentos === []) {
            return;
        }

        // 2. Escribir.
        $instancias = Instancia::where('caso_id', $caso->id)->get();
        $confirmado = $this->confirmado($caso, $instancias);
        $seguidas = $this->instanciasSeguidas($caso, $instancias);
        $this->bandeja->transaccion(function () use ($caso, $radicado, $nuevas, $pdfs, $diferidas, $reintentos, $paraCaso, $instancias, $confirmado, $seguidas, $r, $cargaInicial) {
            $vinculadas = false;
            foreach ($reintentos as $id => $url) {
                Publicacion::whereKey($id)->update(array_filter([
                    'url_pdf' => $url,
                    'url_pdf_intentado_at' => now(),
                    'url_pdf_intentos' => DB::raw('url_pdf_intentos + 1'),
                ], fn ($v) => $v !== null));
            }

            foreach ($paraCaso as $clave => $res) {
                $pub = isset($nuevas[$clave])
                    ? $this->crearPublicacion($res, $radicado, $pdfs[$clave], isset($diferidas[$clave]))
                    : Publicacion::where(...$res->columnaIdentidad())->firstOrFail();

                $regla = self::REGLA_NOMBRE;
                $instancia = $this->asignarInstancia($res->titulo.' '.$res->extracto, $instancias, $this->confirmadoSiPublico($confirmado, (string) $res->titulo));
                if ($instancia === null) {
                    $regla = self::REGLA_RADICADO_EXACTO;
                    $instancia = $this->asignarPorRadicadoExacto((string) $res->titulo, $res->extracto, $radicado, $seguidas);
                }
                if ($this->vincularConCaso($pub->id, $caso->id, $instancia, $radicado, $regla)) {
                    $r->nuevasPublicaciones++;
                    $vinculadas = true;
                    $this->bandeja->encolar(new PublicacionNueva($pub->id, $caso->id, $cargaInicial));
                }
            }
            // Fila nueva de caso_publicacion: casos.ultima_novedad_at, en la misma transacción.
            if ($vinculadas) {
                $caso->marcarNovedad(now());
            }
        });
    }

    /**
     * Publicaciones ya guardadas de estos resultados, por ResultadoPortal::clave().
     *
     * @param  list<ResultadoPortal>  $resultados
     * @return Collection<string, Publicacion>
     */
    private function publicacionesExistentes(array $resultados): Collection
    {
        $archivos = [];
        $contenidos = [];
        foreach ($resultados as $res) {
            if ($res->esContenidoWeb) {
                $contenidos[] = $res->assetEntryId;
            } else {
                $archivos[] = $res->fileEntryId;
            }
        }
        $porArchivo = $archivos === [] ? collect() : Publicacion::whereIn('portal_file_entry_id', $archivos)->get()
            ->keyBy(fn (Publicacion $p) => 'f:'.(int) $p->portal_file_entry_id);
        $porContenido = $contenidos === [] ? collect() : Publicacion::whereIn('portal_asset_entry_id', $contenidos)->get()
            ->keyBy(fn (Publicacion $p) => 'a:'.(int) $p->portal_asset_entry_id);

        return $porArchivo->union($porContenido);
    }

    /**
     * Fila de caso_publicacion. Solo se tolera el duplicado (otra corrida concurrente ya la
     * creó); cualquier otro error (llave foránea, largo) se propaga.
     */
    private function vincularConCaso(int $publicacionId, int $casoId, ?Instancia $instancia, string $radicado, string $regla): bool
    {
        if (DB::table('caso_publicacion')->where('publicacion_id', $publicacionId)->where('caso_id', $casoId)->exists()) {
            return false;
        }
        try {
            DB::table('caso_publicacion')->insert([
                'publicacion_id' => $publicacionId,
                'caso_id' => $casoId,
                'instancia_id' => $instancia?->id,
                'asignacion' => $instancia === null ? 'por_revisar' : 'automatica',
                'radicado_busqueda' => $radicado,
                'asignacion_regla' => $instancia === null ? null : $regla,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /** Hechos del PDF (globales: no dependen del caso). $diferida: la vista no se pidió por el tope. */
    private function crearPublicacion(ResultadoPortal $res, string $radicado, ?string $urlPdf, bool $diferida = false): Publicacion
    {
        $tipo = $this->parser->clasificar($res->titulo, $res->extracto, $radicado);
        [$columna, $id] = $res->columnaIdentidad();
        // Un contenido web no tiene PDF: no se intenta nunca (intentos en 0 y sin fecha).
        $sinIntento = $diferida || $res->esContenidoWeb;

        return Publicacion::firstOrCreate([$columna => $id], [
            'titulo' => TextoFuente::corto($res->titulo),
            'tipo' => $tipo,
            'numero_estado' => $tipo === 'estado' ? TextoFuente::corto($this->parser->numeroEstado($res->titulo)) : null,
            'fecha_fijacion' => $tipo === 'estado' ? $this->parser->fechaFijacionDeEstado($res->titulo) : null,
            'subida_at' => $res->subidaAt === null ? null : Carbon::instance($res->subidaAt)->utc(),
            'subida_por' => TextoFuente::corto($res->subidaPor),
            'url_vista' => $res->urlVista,
            'url_pdf' => $urlPdf,
            'url_pdf_intentos' => $sinIntento ? 0 : 1,
            'url_pdf_intentado_at' => $sinIntento ? null : now(),
            'extracto' => $res->extracto,
            'vista_primera_vez_at' => now(),
        ]);
    }

    private function tocaReintentarPdf(Publicacion $p): bool
    {
        return $p->url_pdf === null
            && $p->portal_asset_entry_id === null // contenido web: no tiene PDF
            && (int) $p->url_pdf_intentos < ReconciliadorCaso::MAX_INTENTOS_PDF
            && ($p->url_pdf_intentado_at === null || $p->url_pdf_intentado_at->lte(now()->subHours(ReconciliadorCaso::REINTENTO_HORAS)));
    }

    private function pedirPdf(ClientePortal $portal, ResultadoPortal $res, ResultadoRecoleccion $r): ?string
    {
        try {
            return $portal->urlPdf($res);
        } catch (ErrorFuente $e) {
            $r->secundario('portal', $e->tipo, "PDF de la publicación {$res->clave()}: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Lo que quedó por_revisar sin instancia se vuelve a intentar asignar: al aparecer instancias
     * nuevas (CPNU) y tras cada corrida del portal (regla del radicado exacto, también para las
     * filas de antes de ella).
     */
    public function reasignarPorRevisar(Caso $caso, ResultadoRecoleccion $r): void
    {
        $filas = DB::table('caso_publicacion')
            ->join('publicaciones', 'publicaciones.id', '=', 'caso_publicacion.publicacion_id')
            ->where('caso_publicacion.caso_id', $caso->id)
            ->whereNull('caso_publicacion.instancia_id')
            ->where('caso_publicacion.asignacion', 'por_revisar')
            ->get(['caso_publicacion.id', 'caso_publicacion.publicacion_id', 'caso_publicacion.radicado_busqueda', 'publicaciones.titulo', 'publicaciones.extracto']);
        if ($filas->isEmpty()) {
            return;
        }

        $instancias = Instancia::where('caso_id', $caso->id)->get();
        if ($instancias->isEmpty()) {
            return;
        }
        $confirmado = $this->confirmado($caso, $instancias);
        $seguidas = $this->instanciasSeguidas($caso, $instancias);
        $radicadoUnico = $this->radicadoUnicoSinEstado($caso, $filas);
        $this->bandeja->transaccion(function () use ($filas, $instancias, $confirmado, $seguidas, $radicadoUnico, $r) {
            foreach ($filas as $f) {
                $busqueda = $f->radicado_busqueda ?? ($radicadoUnico[(int) $f->publicacion_id] ?? null);
                $regla = self::REGLA_NOMBRE;
                $instancia = $this->asignarInstancia($f->titulo.' '.$f->extracto, $instancias, $this->confirmadoSiPublico($confirmado, (string) $f->titulo));
                if ($instancia === null && $busqueda !== null) {
                    $regla = self::REGLA_RADICADO_EXACTO;
                    $instancia = $this->asignarPorRadicadoExacto((string) $f->titulo, $f->extracto, $busqueda, $seguidas);
                }
                if ($instancia !== null) {
                    DB::table('caso_publicacion')->where('id', $f->id)->update([
                        'instancia_id' => $instancia->id, 'asignacion' => 'automatica', 'asignacion_regla' => $regla, 'updated_at' => now(),
                    ]);
                    $r->reasignadas++;
                }
            }
        });
    }

    /**
     * Regla del radicado exacto (Task 10; dueño: que nada quede por revisar). Una publicación que
     * trajo la búsqueda por el radicado completo $radicado va a la ÚNICA instancia seguida del caso
     * si es de ese radicado y el título y el extracto no nombran otro juzgado:
     * - un título con prefijo de juzgado ("<juzgado>_DD-MM-AAAA") tiene que ser de su juzgado
     *   (CoincidenciaEstado::juzgadoCoincide) o del juzgado confirmado del caso cuando ese es el
     *   de la instancia;
     * - un texto que nombra un juzgado, tribunal o corte tiene que nombrar el de la instancia
     *   (ComparadorDespachos); sin nombre de despacho conocido no se puede comprobar: no se asigna.
     * Con dos o más instancias seguidas no se asigna (el desempate es asignarInstancia()).
     *
     * @param  Collection<int, Instancia>  $seguidas  instancias seguidas del caso
     */
    public function asignarPorRadicadoExacto(string $titulo, ?string $extracto, string $radicado, Collection $seguidas): ?Instancia
    {
        if ($seguidas->count() !== 1 || ! preg_match('/^\d{23}$/', $radicado)) {
            return null;
        }
        /** @var Instancia $i */
        $i = $seguidas->first();
        if ($i->radicado !== $radicado) {
            return null;
        }
        if (PrefijoEstado::deTitulo($titulo) !== null) {
            if ($this->coincidencia->juzgadoCoincide($i, $titulo)) {
                return $i;
            }
            $confirmado = Seguimiento::codigosConfirmados([(int) $i->caso_id])[(int) $i->caso_id] ?? null;

            return $confirmado !== null && (string) $i->cod_despacho === $confirmado
                && $this->coincidencia->codigoDeTitulo($titulo) === $confirmado ? $i : null;
        }
        $texto = $titulo.' '.$extracto;
        if (self::nombraDespacho($texto)) {
            return trim((string) $i->despacho_nombre) !== '' && ComparadorDespachos::coincide($i->despacho_nombre, $texto) ? $i : null;
        }

        return $i;
    }

    /** ¿El texto nombra un despacho judicial (juzgado, tribunal o corte)? */
    private static function nombraDespacho(string $texto): bool
    {
        $normal = ComparadorDespachos::normalizar($texto);

        return preg_match('/\b(?:'.implode('|', ComparadorDespachos::ENCABEZADOS).')S?\b/', $normal) === 1;
    }

    /**
     * Instancias seguidas del caso: su radicado está en un seguimiento activo hoy. Una consulta.
     *
     * @param  Collection<int, Instancia>  $instancias
     * @return Collection<int, Instancia>
     */
    private function instanciasSeguidas(Caso $caso, Collection $instancias): Collection
    {
        if ($instancias->isEmpty()) {
            return $instancias;
        }
        $seguidos = array_flip($this->radicadosSeguidos($caso));

        return $instancias->filter(fn (Instancia $i) => isset($seguidos[$i->radicado]))->values();
    }

    /** @return list<string> */
    private function radicadosSeguidos(Caso $caso): array
    {
        return DB::table('seguimiento_radicados')
            ->whereIn('seguimiento_id', Seguimiento::sinAislamiento()->where('caso_id', $caso->id)->activoHoy()->select('id'))
            ->distinct()->pluck('radicado')->map(fn ($r) => (string) $r)->all();
    }

    /**
     * Filas de antes de radicado_busqueda: si el caso sigue un solo radicado y la fila no salió de
     * un estado leído (sin estado_filas de esa publicación y caso), la trajo la búsqueda por ese
     * radicado.
     *
     * @return array<int, string> publicacion_id => radicado
     */
    private function radicadoUnicoSinEstado(Caso $caso, Collection $filas): array
    {
        $viejas = $filas->whereNull('radicado_busqueda')->pluck('publicacion_id')->map(fn ($id) => (int) $id)->all();
        if ($viejas === []) {
            return [];
        }
        $seguidos = $this->radicadosSeguidos($caso);
        if (count($seguidos) !== 1) {
            return [];
        }
        $deEstado = array_flip(DB::table('estado_filas')->where('caso_id', $caso->id)->whereIn('publicacion_id', $viejas)
            ->distinct()->pluck('publicacion_id')->map(fn ($id) => (int) $id)->all());

        return array_fill_keys(array_values(array_filter($viejas, fn ($id) => ! isset($deEstado[$id]))), $seguidos[0]);
    }

    /**
     * Instancia del caso a la que pertenece una publicación, o null si no hay certeza (spec 6.4:
     * por despacho judicial). Una instancia es candidata si el título/extracto trae:
     * - su radicado completo (admitiendo separadores entre dígitos) y, si se conoce el nombre de
     *   su despacho, también ese nombre; o
     * - su forma corta AAAA-NNNNN-TT y SIEMPRE el nombre de su despacho.
     * Debe haber exactamente una candidata. Nunca se adivina: entre varias candidatas solo
     * desempata el juzgado actual confirmado del caso (Task 9; la única candidata con ese
     * cod_despacho). El llamador pasa $confirmado solo si la publicación es de ese juzgado
     * (confirmadoSiPublico()).
     *
     * @param  Collection<int, Instancia>  $instancias
     * @param  ?string  $confirmado  Seguimiento::codigosConfirmados() del caso
     */
    public function asignarInstancia(string $texto, Collection $instancias, ?string $confirmado = null): ?Instancia
    {
        $candidatas = $instancias->filter(function (Instancia $i) use ($texto) {
            $rad = Radicado::desdeTexto($i->radicado);
            // Dígitos con separadores opcionales ("05001-31-03-001-2024-00001-00"), sin unir radicados vecinos.
            $completo = preg_match('/(?<!\d)'.implode('[\s.\-]?', str_split($rad->completo())).'(?!\d)/u', $texto) === 1;
            $corto = preg_match('/(?<!\d)'.$rad->anio().'\s*-\s*'.substr($rad->completo(), 16, 5).'\s*-\s*'.$rad->terminacion().'(?!\d)/u', $texto) === 1;
            if (! $completo && ! $corto) {
                return false;
            }
            if (trim((string) $i->despacho_nombre) !== '') {
                return ComparadorDespachos::coincide($i->despacho_nombre, $texto);
            }

            return $completo;
        });

        if ($candidatas->count() > 1 && $confirmado !== null) {
            $candidatas = $candidatas->filter(fn (Instancia $i) => (string) $i->cod_despacho === $confirmado);
        }

        return $candidatas->count() === 1 ? $candidatas->first() : null;
    }

    /**
     * El confirmado solo desempata si el juzgado que publicó (prefijo del título → codigo del
     * directorio, como en CoincidenciaEstado::desempatar) es ese mismo juzgado.
     */
    private function confirmadoSiPublico(?string $confirmado, string $titulo): ?string
    {
        return $confirmado !== null && $this->coincidencia->codigoDeTitulo($titulo) === $confirmado ? $confirmado : null;
    }

    /**
     * Juzgado confirmado del caso, solo si hace falta (más de una instancia: con una no hay
     * empate posible). Una consulta.
     *
     * @param  Collection<int, Instancia>  $instancias
     */
    private function confirmado(Caso $caso, Collection $instancias): ?string
    {
        return $instancias->count() > 1 ? (Seguimiento::codigosConfirmados([(int) $caso->id])[(int) $caso->id] ?? null) : null;
    }
}
