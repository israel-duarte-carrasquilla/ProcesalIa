<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\CodigoDespacho;
use App\Dominio\Despachos\PrefijoEstado;
use App\Dominio\Estados\LectorEstadoJusticiaXxi;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Fuentes\Portal\TextoPdf;
use App\Models\Caso;
use App\Models\CatalogoDespacho;
use App\Models\DespachoPortal;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Models\Publicacion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Estados del historial de UN caso nuevo (Plan 2c, Task 10). Trabaja sobre lo que trajo la
 * búsqueda por radicado de todas las páginas (ReconciliadorPortal, en la fase completa de
 * CargaInicialCaso): cada publicación del caso que es un estado (tipo estado, o título
 * "<juzgado>_DD-MM-AAAA") y que no se pudo leer antes como ilegible:
 * - con texto guardado (estado_texto): se lee de ahí, sin descargar;
 * - sin texto (no leída, o leída antes de guardarse el texto): vista → PDF → TextoPdf (con sus
 *   topes de memoria) → LectorEstadoJusticiaXxi, y se guarda el texto;
 * - el juzgado del estado sale del prefijo del título o, si no lo trae, del encabezado del PDF
 *   (juzgadoDeEncabezado()); nunca se adivina;
 * - RegistradorEstado guarda SOLO las filas de este caso, con su fecha_estado y la fijación del
 *   estado, y los eventos con cargaInicial = true; un PDF que no es de Justicia XXI queda con
 *   lectura_fallida_at (no se vuelve a bajar).
 * Una publicación que ya tiene filas de este caso (la corrida de estados la leyó con el caso ya
 * seguido) se salta.
 *
 * Tope por corrida: $maxPdfs descargas y el presupuesto de tiempo; lo demás queda para una
 * continuación (cursor: id de la última publicación hecha). Al final de cada corrida,
 * ResolverFilaEstado sobre todas las filas del caso sin confirmar (sin la ventana de 10 días de la
 * recolección: es historial).
 */
final class CargaInicialEstados
{
    public function __construct(
        private readonly RegistradorEstado $registrador,
        private readonly TextoPdf $textoPdf = new TextoPdf,
        private readonly LectorEstadoJusticiaXxi $lector = new LectorEstadoJusticiaXxi,
        private readonly ResolverFilaEstado $resolver = new ResolverFilaEstado,
    ) {}

    /**
     * @param  int  $despuesDe  cursor: solo publicaciones con id mayor
     * @param  int  $hasta  timestamp desde el que no se empieza otra descarga
     * @param  ?callable(int): void  $enCurso  avisa la publicación que se está leyendo (para failed())
     * @return array{leidos: int, descargas: int, filas: int, ultimo: int, pendientes: bool}
     */
    public function procesar(Caso $caso, ClientePortal $portal, int $despuesDe, int $maxPdfs, int $hasta, ?callable $enCurso = null): array
    {
        $out = ['leidos' => 0, 'descargas' => 0, 'filas' => 0, 'ultimo' => $despuesDe, 'pendientes' => false];
        $yaConFilas = array_flip(EstadoFila::where('caso_id', $caso->id)->distinct()->pluck('publicacion_id')->map(fn ($id) => (int) $id)->all());

        foreach ($this->estadosDelCaso($caso, $despuesDe) as $pub) {
            if (isset($yaConFilas[(int) $pub->id])) {
                $out['ultimo'] = (int) $pub->id;

                continue;
            }
            $res = self::resultado($pub);
            $url = $pub->url_pdf;
            $texto = $pub->textoEstado();
            $nuevoTexto = null;
            if ($texto === null) {
                if ($out['descargas'] >= $maxPdfs || now()->getTimestamp() >= $hasta) {
                    $out['pendientes'] = true;

                    break;
                }
                if ($enCurso !== null) {
                    $enCurso((int) $pub->id);
                }
                $out['descargas']++;
                try {
                    $url ??= $portal->urlPdf($res) ?? throw new ErrorFuente(ErrorFuente::FORMATO, 'La vista no trae el PDF.', 'portal');
                    $bytes = $portal->descargarPdf($url);
                } catch (ErrorFuente $e) {
                    if (self::transitorio($e)) {
                        // El portal no responde: se sigue en la continuación, desde este mismo estado.
                        Log::info('Carga inicial: falló la descarga de un estado; se reintenta en la continuación.', ['caso_id' => $caso->id, 'tipo' => $e->tipo]);
                        $out['pendientes'] = true;

                        break;
                    }
                    // 404, otro host, demasiado grande: este archivo no se puede leer.
                    $this->registrador->marcarLecturaFallida($res, $url);
                    $out['ultimo'] = (int) $pub->id;

                    continue;
                }
                try {
                    $texto = $this->textoPdf->extraer($bytes);
                } catch (ErrorFuente) {
                    $texto = '';
                }
                unset($bytes);
                $nuevoTexto = $texto;
            }

            $estados = $this->lector->leer($texto);
            if ($estados === []) {
                if ($pub->lectura_fallida_at === null && $pub->estado_leido_at === null) {
                    $this->registrador->marcarLecturaFallida($res, $url); // no es de Justicia XXI
                }
                $out['ultimo'] = (int) $pub->id;

                continue;
            }
            $juzgado = $this->juzgadoDeTitulo((string) $pub->titulo) ?? $this->juzgadoDeEncabezado($estados[0]->juzgado, $caso);
            $r = $this->registrador->registrar($res, $url, $estados, $juzgado, null,
                $nuevoTexto, (int) $caso->id, cargaInicial: true);
            $out['leidos']++;
            $out['filas'] += $r['filas'];
            $out['ultimo'] = (int) $pub->id;
        }

        $this->resolverFilas((int) $caso->id);

        return $out;
    }

    /**
     * Publicaciones del caso que son estados (por tipo o por título), aún por leer para él.
     *
     * @return list<Publicacion>
     */
    private function estadosDelCaso(Caso $caso, int $despuesDe): array
    {
        return Publicacion::query()
            ->whereIn('id', DB::table('caso_publicacion')->where('caso_id', $caso->id)->select('publicacion_id'))
            ->where('id', '>', $despuesDe)
            ->whereNotNull('portal_file_entry_id')
            ->whereNull('lectura_fallida_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Publicacion $p) => $p->tipo === 'estado' || PrefijoEstado::deTitulo((string) $p->titulo) !== null)
            ->values()
            ->all();
    }

    /** Juzgado del directorio cuyo prefijo (principal o alterno) trae el título; null si ninguno o varios. */
    private function juzgadoDeTitulo(string $titulo): ?DespachoPortal
    {
        $leido = PrefijoEstado::deTitulo($titulo);
        if ($leido === null) {
            return null;
        }
        $filas = DespachoPortal::where('prefijo_portal', $leido['prefijo'])->get();
        if ($filas->isEmpty()) {
            $filas = DespachoPortal::whereNotNull('prefijos_alternos')->get()
                ->filter(fn (DespachoPortal $d) => in_array($leido['prefijo'], (array) $d->prefijos_alternos, true));
        }

        return $filas->count() === 1 ? $filas->first() : null;
    }

    /**
     * Juzgado del encabezado del PDF ("Juzgado De Circuito - Familia 009 Barranquilla", el mismo
     * formato que el prefijo del portal) cuando el título no lo trae (p. ej. "ESTADO 168 DE
     * NOVIEMBRE 18 DEL 2026.pdf"): la fila del directorio con ese prefijo, o, si no hay, el
     * despacho del catálogo de una instancia del caso (por su código real) cuyo prefijo generado es
     * ese encabezado (fila sin guardar, solo para comprobar el juzgado en RegistradorEstado). null
     * si no se reconoce: la fila queda por_revisar, como siempre.
     */
    private function juzgadoDeEncabezado(string $encabezado, Caso $caso): ?DespachoPortal
    {
        $formas = self::formas($encabezado);
        if ($formas === []) {
            return null;
        }
        $filas = DespachoPortal::whereIn('prefijo_portal', $formas)->get();
        if ($filas->count() === 1) {
            return $filas->first();
        }
        $codigos = Instancia::where('caso_id', $caso->id)->where('cod_despacho_provisional', false)
            ->pluck('cod_despacho')->map(fn ($c) => (string) $c)->filter(fn (string $c) => CodigoDespacho::valido($c))->unique()->values()->all();
        $hallados = CatalogoDespacho::where('activo', true)->whereIn('codigo', $codigos)->get()
            ->filter(fn (CatalogoDespacho $d) => array_intersect($formas, PrefijoEstado::generar($d)) !== [])
            ->pluck('codigo')->unique()->values();
        if ($hallados->count() !== 1) {
            return null;
        }
        $codigo = (string) $hallados->first();

        return DespachoPortal::where('codigo', $codigo)->first()
            ?? (new DespachoPortal)->forceFill(['codigo' => $codigo, 'despacho_nombre' => '['.$codigo.']']);
    }

    /** @return list<string> el encabezado en minúsculas, sin tildes (con y sin "ñ"), espacios colapsados */
    private static function formas(string $texto): array
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($texto), 'UTF-8')));
        if ($t === '') {
            return [];
        }
        $sinTildes = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        return array_values(array_unique([$t, $sinTildes, strtr($sinTildes, ['ñ' => 'n'])]));
    }

    private function resolverFilas(int $casoId): void
    {
        foreach (EstadoFila::where('caso_id', $casoId)->whereNull('confirmada_cpnu_at')->orderBy('id')->get() as $fila) {
            try {
                $this->resolver->resolver($fila);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Red, 5xx o 429: vale la pena reintentar. */
    private static function transitorio(ErrorFuente $e): bool
    {
        return $e->tipo === ErrorFuente::RED || ($e->tipo === ErrorFuente::HTTP && ($e->httpStatus === null || $e->httpStatus >= 500 || $e->httpStatus === 429));
    }

    private static function resultado(Publicacion $p): ResultadoPortal
    {
        return new ResultadoPortal(
            (int) $p->portal_file_entry_id,
            (string) $p->titulo,
            $p->subida_at === null ? null : Carbon::instance($p->subida_at)->toDateTimeImmutable(),
            $p->subida_por,
            $p->extracto,
            (string) $p->url_vista,
        );
    }
}
