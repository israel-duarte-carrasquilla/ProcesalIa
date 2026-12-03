<?php

namespace App\Recoleccion;

use App\Dominio\Fijacion\CalculadoraFijacion;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ParserPortal;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Revision;
use App\Models\Seguimiento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Recolección de UN caso (spec 6.4): CPNU, portal y luego regla de fijación (6.5).
 *
 * - Primero se consulta la fuente (sin transacción abierta) y luego se escribe en una
 *   transacción por fuente y por radicado: una falla de CPNU no deshace lo del portal.
 * - Cada evento se guarda en novedades_pendientes dentro de la misma transacción que la fila
 *   nueva y se despacha al confirmar (bandeja de salida): nunca se pierde uno.
 * - Idempotente: las filas se identifican por los ids de la fuente; correr dos veces seguidas
 *   no crea ni emite nada.
 * - Revisiones: resultado 'error' solo cuando falla la búsqueda (buscarPorRadicado / buscar) o
 *   hay un error interno (error_tipo 'interno'; no es caída de la fuente). Las fallas
 *   secundarias (detalle, sujetos, actuaciones, documentos, PDF) dejan 'ok'/'sin_cambios' con
 *   error_tipo 'secundario'.
 * - Tope por radicado y por corrida de consultas secundarias (fuentes.recoleccion.
 *   max_documentos_por_corrida y max_vistas_por_corrida): lo que pasa del tope se guarda igual
 *   (fila nueva y evento, una sola vez) pero sin documentos / url_pdf, con intentos = 0 y sin
 *   fecha de intento, y los reintentos de las corridas siguientes lo completan.
 * - El lock por caso lo pone PlanificadorRecoleccion (quien programa las corridas).
 *
 * Esta clase orquesta y registra las revisiones; el trabajo está en ReconciliadorCpnu
 * (con ConsultaCpnu e IdentidadInstancia), ReconciliadorPortal y RecalculadorFijacion, que
 * comparten una BandejaSalida.
 */
class ReconciliadorCaso
{
    public const FUENTES = ['cpnu', 'portal'];

    public const REINTENTO_HORAS = 6;

    public const MAX_INTENTOS_PDF = 5;

    public const MAX_INTENTOS_DOCUMENTOS = 3;

    public const RECALCULO_HORAS = 24;

    private readonly BandejaSalida $bandeja;

    private readonly RecalculadorFijacion $fijacion;

    private readonly ReconciliadorPortal $portal;

    private readonly ReconciliadorCpnu $cpnu;

    public function __construct(
        DespachadorNovedades $despachador,
        private readonly ParserPortal $parser = new ParserPortal,
        CalculadoraFijacion $calculadora = new CalculadoraFijacion,
    ) {
        $this->bandeja = new BandejaSalida($despachador);
        $this->fijacion = new RecalculadorFijacion($this->bandeja, $parser, $calculadora);
        $this->portal = new ReconciliadorPortal($this->bandeja, $parser);
        $this->cpnu = new ReconciliadorCpnu($this->bandeja);
    }

    /**
     * @param  list<string>  $fuentes  subconjunto de ['cpnu', 'portal'] (para saltar una fuente caída)
     * @param  bool  $ligera  revisión ligera de CPNU (Task 11, ReconciliadorCpnu::radicado()); la revisión queda con modo 'ligera'
     * @param  bool  $forzarActuaciones  prioritaria: pide las actuaciones nuevas aunque la fecha de CPNU no cambie
     * @param  bool  $revisarPagina  lote nocturno (RevisionTardias): las instancias de turno leen su página de actuaciones
     */
    public function recolectar(Caso $caso, ClienteCpnu $cpnu, ClientePortal $portal, array $fuentes = self::FUENTES, bool $ligera = false, bool $forzarActuaciones = false, bool $revisarPagina = false): ResultadoRecoleccion
    {
        $this->cpnu->reiniciar();
        $r = new ResultadoRecoleccion;
        $radicados = $this->radicadosSeguidos($caso);

        if (in_array('cpnu', $fuentes, true)) {
            $this->conRevision($caso, 'cpnu', $r, function () use ($caso, $cpnu, $radicados, $r, $ligera, $forzarActuaciones, $revisarPagina) {
                foreach ($radicados as $radicado) {
                    // Tras un 403/429 de CPNU (en esta corrida o en otra), no se le pide nada más.
                    if (LimiteCpnu::activo()) {
                        $r->error('cpnu', ErrorFuente::LIMITADO, "{$radicado}: ".LimiteCpnu::MENSAJE_OMITIDO);

                        continue;
                    }
                    $this->protegido($r, 'cpnu', $radicado, fn () => $this->cpnu->radicado($caso, $radicado, $cpnu, $r, $ligera, $forzarActuaciones, $revisarPagina));
                }
                $this->protegido($r, 'cpnu', 'solo portal', fn () => $this->cpnu->actualizarSoloPortal($caso, $r));
                if ($r->nuevasInstancias > 0) {
                    $this->protegido($r, 'cpnu', 'reasignación', fn () => $this->portal->reasignarPorRevisar($caso, $r));
                }
            }, $ligera ? 'ligera' : null);
        }

        if (in_array('portal', $fuentes, true)) {
            // Primera corrida del portal para el caso: ninguna revisión anterior sin error.
            $cargaInicial = ! Revision::where('caso_id', $caso->id)->where('fuente', 'portal')->where('resultado', '!=', 'error')->exists();
            $this->conRevision($caso, 'portal', $r, function () use ($caso, $portal, $radicados, $r, $cargaInicial) {
                foreach ($radicados as $radicado) {
                    $this->protegido($r, 'portal', $radicado, fn () => $this->portal->radicado($caso, $radicado, $portal, $r, $cargaInicial));
                }
                // Regla del radicado exacto (Task 10) también sobre lo que quedó por_revisar antes.
                $this->protegido($r, 'portal', 'reasignación', fn () => $this->portal->reasignarPorRevisar($caso, $r));
            });
        }

        $this->fijacion->recalcularSiHaceFalta($caso, $r, $this->cpnu->actuacionesCreadas());

        return $r;
    }

    /** @return list<string> radicados completos seguidos por seguimientos activos del caso */
    public function radicadosSeguidos(Caso $caso): array
    {
        $seguimientos = Seguimiento::sinAislamiento()
            ->where('caso_id', $caso->id)
            ->activoHoy()
            ->pluck('id');

        return DB::table('seguimiento_radicados')
            ->whereIn('seguimiento_id', $seguimientos)
            ->distinct()
            ->orderBy('radicado')
            ->pluck('radicado')
            ->filter(fn (string $rad) => str_starts_with($rad, $caso->radicado_base))
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------ infraestructura

    /** Cualquier falla inesperada se reporta, queda como 'interno' y se sigue con lo demás. */
    private function protegido(ResultadoRecoleccion $r, string $fuente, string $contexto, callable $trabajo): void
    {
        try {
            $trabajo();
        } catch (ErrorFuente $e) {
            if ($e->tipo === ErrorFuente::LIMITADO) {
                ReconciliadorCpnu::limitado($r, $contexto, $e);

                return;
            }
            $r->secundario($fuente, $e->tipo, "{$contexto}: {$e->getMessage()}");
        } catch (Throwable $e) {
            report($e);
            $r->error($fuente, 'interno', "{$contexto}: ".$e::class.': '.$e->getMessage());
        }
    }

    private function conRevision(Caso $caso, string $fuente, ResultadoRecoleccion $r, callable $trabajo, ?string $modo = null): void
    {
        $inicio = now();
        $t0 = hrtime(true);
        $antes = $r->totalNuevos();
        $desde = fn (array $porFuente) => count($porFuente[$fuente] ?? []);
        [$e0, $s0, $a0] = [$desde($r->errores), $desde($r->secundarios), $desde($r->avisos)];

        $trabajo();

        $errores = array_slice($r->errores[$fuente] ?? [], $e0);
        $secundarios = array_slice($r->secundarios[$fuente] ?? [], $s0);
        $avisos = array_slice($r->avisos[$fuente] ?? [], $a0);
        $mensajes = array_merge(array_column($errores, 'mensaje'), array_column($secundarios, 'mensaje'), $avisos);

        if ($errores !== []) {
            $resultado = 'error';
            // Una falla de la fuente prevalece sobre un error interno al informar el tipo.
            $tipos = array_column($errores, 'tipo');
            $tipo = current(array_filter($tipos, fn ($t) => $t !== 'interno')) ?: 'interno';
        } else {
            $resultado = $r->totalNuevos() > $antes ? 'ok' : 'sin_cambios';
            $tipo = $secundarios !== [] ? 'secundario' : ($avisos !== [] ? 'aviso' : null);
        }

        Revision::create([
            'fuente' => $fuente,
            'caso_id' => $caso->id,
            'inicio' => $inicio,
            'duracion_ms' => (int) round((hrtime(true) - $t0) / 1e6),
            'resultado' => $resultado,
            'error_tipo' => $tipo,
            'error_mensaje' => $mensajes === [] ? null : implode(' | ', $mensajes),
            'modo' => $modo,
        ]);

        if ($resultado !== 'error') {
            $caso->marcarRevision($fuente, $inicio);
        }
    }

    // ------------------------------------------------------------------ CPNU (ReconciliadorCpnu)

    /** Sin tildes, espacios colapsados, mayúsculas (spec 6.3). */
    public static function nombreNormalizado(string $nombre): string
    {
        return TextoFuente::nombreNormalizado($nombre);
    }

    // ------------------------------------------------------------------ portal (ReconciliadorPortal)

    /**
     * Instancia del caso a la que pertenece una publicación, o null si no hay certeza (ver
     * ReconciliadorPortal::asignarInstancia()).
     *
     * @param  Collection<int, Instancia>  $instancias
     */
    public function asignarInstancia(string $texto, Collection $instancias): ?Instancia
    {
        return $this->portal->asignarInstancia($texto, $instancias);
    }

    // ------------------------------------------------------------------ fijación (RecalculadorFijacion)

    /** Clave de lote de una publicación para la regla de fijación (ver RecalculadorFijacion::lote()). */
    public static function lote(Publicacion $p): ?string
    {
        return RecalculadorFijacion::lote($p);
    }

    /** Minúsculas, sin tildes, sin extensión, espacios y guiones bajos colapsados. */
    public static function nombreArchivo(string $nombre): string
    {
        return TextoFuente::nombreArchivo($nombre);
    }
}
