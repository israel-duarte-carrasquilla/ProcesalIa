<?php

namespace App\Jobs;

use App\Dominio\Calendario\CalendarioHabil;
use App\Dominio\Despachos\PrefijoEstado;
use App\Dominio\Estados\LectorEstadoJusticiaXxi;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Fuentes\Portal\TextoPdf;
use App\Models\DespachoPortal;
use App\Models\Publicacion;
use App\Recoleccion\ColasEstados;
use App\Recoleccion\DirectorioDespachos;
use App\Recoleccion\EstadosDelDia;
use App\Recoleccion\RegistradorEstado;
use App\Recoleccion\ResumenCorrida;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Estado del día de UN juzgado (Plan 2c, Task 3): búsqueda exacta "<prefijo>_DD-MM-AAAA" en el
 * portal para el día y los 2 hábiles anteriores (estados subidos tarde o titulados con la fecha
 * en que se generaron; si no trae nada, cada prefijo alterno en orden; el que lo encuentra pasa a
 * principal), y por cada resultado de ese prefijo aún no leído: vista → PDF → texto → lector →
 * RegistradorEstado. Los casos que aparecen van a la cola prioritaria, una vez por estado.
 *
 * Nunca se pierde un caso:
 * - PDF que no es de Justicia XXI (lector vacío, texto ilegible o una bomba que TextoPdf corta):
 *   el juzgado queda sin_formato y sus casos van por radicado; ese archivo queda con
 *   lectura_fallida_at y no se vuelve a descargar. Se siguen buscando sus estados NUEVOS en cada
 *   corrida (con sus casos también por radicado); la primera lectura buena lo limpia, y vence a
 *   los 7 días sin una falla que lo confirme.
 * - Falla de la búsqueda o la descarga: sus casos van por radicado en esta corrida.
 * - Prefijo viejo (sin estado leído en 3 días hábiles, o nunca): sus casos van también por
 *   radicado ("prefijo sin resultados").
 *
 * Un estado ya leído (publicaciones.estado_leido_at) no se vuelve a descargar; las corridas
 * siguientes del día solo leen los estados nuevos (hay suplementarios).
 *
 * Un intento, 120 s, failOnTimeout (un PDF hostil lento no retiene al worker; el worker de
 * producción vive unos 290 s).
 */
class DescargarEstadoDespacho implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Memoria mínima para pdfparser (unas 38 veces lo decodificado; TextoPdf lo acota a 8 MB). */
    public const MEMORIA_MINIMA = '384M';

    /** Días hábiles anteriores al de la corrida en que también se busca (estados tardíos). */
    public const DIAS_ANTERIORES = 2;

    public int $timeout = 120;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /** Único por juzgado y día: una corrida no lo encola de nuevo mientras el anterior siga en cola o en curso. */
    public int $uniqueFor = 7200;

    /**
     * @param  string  $dia  'Y-m-d', día de Bogotá
     * @param  ?string  $corridaId  para sumar los conteos de la corrida (ResumenCorrida)
     */
    public function __construct(public int $despachoPortalId, public string $dia, public ?string $corridaId = null)
    {
        // Cola propia: no espera detrás de los lotes de recolección de 300 s.
        $this->onQueue((string) config('fuentes.estados.cola', 'estados'));
    }

    public function uniqueId(): string
    {
        return "{$this->despachoPortalId}:{$this->dia}";
    }

    public function handle(ClientePortal $portal, TextoPdf $textoPdf, LectorEstadoJusticiaXxi $lector, RegistradorEstado $registrador, DirectorioDespachos $directorio): void
    {
        try {
            $this->procesar($portal, $textoPdf, $lector, $registrador, $directorio);
        } catch (Throwable $e) {
            // Error inesperado: los casos del juzgado no se pierden, van por radicado.
            $this->sumar('fallidos');
            $this->resultado(EstadosDelDia::FALLIDO);
            $this->casosPorRadicado($directorio);
            throw $e;
        }
    }

    /** Timeout (failOnTimeout) u otra falla en la cola: sus casos van por radicado (sin duplicar). */
    public function failed(?Throwable $e = null): void
    {
        $this->resultado(EstadosDelDia::FALLIDO);
        $this->casosPorRadicado(app(DirectorioDespachos::class));
    }

    private function casosPorRadicado(DirectorioDespachos $directorio): void
    {
        $juzgado = DespachoPortal::find($this->despachoPortalId);
        if ($juzgado !== null) {
            $this->porRadicado($directorio, $juzgado);
        }
    }

    private function procesar(ClientePortal $portal, TextoPdf $textoPdf, LectorEstadoJusticiaXxi $lector, RegistradorEstado $registrador, DirectorioDespachos $directorio): void
    {
        self::asegurarMemoria();
        $juzgado = DespachoPortal::find($this->despachoPortalId);
        if ($juzgado === null || trim((string) $juzgado->prefijo_portal) === '') {
            return;
        }
        // Sin formato vigente: se sigue buscando su estado, pero sus casos van también por radicado.
        $sinFormato = $juzgado->sinFormatoVigente();
        $juzgado->forceFill(['ultimo_intento_at' => now()]);
        if ($juzgado->sin_formato && ! $sinFormato) {
            Log::info('Corrida de estados: venció sin_formato del juzgado (7 días sin confirmarse); se vuelve a leer su estado.', ['despacho_portal_id' => $juzgado->id]);
            $this->limpiarSinFormato($juzgado);
        }
        $juzgado->save();
        if ($sinFormato) {
            $this->porRadicado($directorio, $juzgado);
        }

        try {
            $resultados = $this->buscar($portal, $juzgado, $this->diasABuscar());
        } catch (ErrorFuente $e) {
            $this->fallo($directorio, $juzgado, 'búsqueda', $e);

            return;
        }
        $this->sumar('estadosEncontrados', count($resultados));

        $leidos = 0;
        $filas = 0;
        $incompletos = 0;
        $prioritaria = 0;
        $ultima = null;
        $problema = false;
        foreach ($resultados as $res) {
            if ($this->yaLeido($res)) {
                continue;
            }
            // Leído solo para la carga inicial de un caso (Task 10): sale del texto guardado.
            [$url, $texto] = $this->textoGuardado($res);
            if ($texto === null) {
                try {
                    $url = $portal->urlPdf($res) ?? throw new ErrorFuente(ErrorFuente::FORMATO, 'La vista no trae el PDF.', 'portal');
                    $bytes = $portal->descargarPdf($url);
                } catch (ErrorFuente $e) {
                    $this->fallo($directorio, $juzgado, 'descarga', $e);
                    $problema = true;

                    break;
                }
                try {
                    $texto = $textoPdf->extraer($bytes);
                } catch (ErrorFuente $e) {
                    $texto = '';
                }
                unset($bytes);
            }
            $estados = $lector->leer($texto);
            if ($estados === []) {
                $registrador->marcarLecturaFallida($res, $url); // ese archivo no se vuelve a bajar
                $this->marcarSinFormato($directorio, $juzgado);
                $problema = true;

                break;
            }

            $r = $registrador->registrar($res, $url, $estados, $juzgado, $this->dia, $texto);
            $leidos++;
            $filas += $r['filas'];
            $incompletos += $r['incompletos'] > 0 ? 1 : 0;
            $ultima = max($ultima ?? $r['fecha'], $r['fecha']);
            $prioritaria += count(ColasEstados::prioritaria($r['casos'], $r['publicacion_id']));
        }

        if ($leidos > 0) {
            $anterior = $juzgado->ultimo_estado_fecha?->format('Y-m-d');
            $juzgado->forceFill(['ultimo_estado_fecha' => max($anterior ?? $ultima, $ultima)]);
            if ($juzgado->sin_formato && ! $problema) {
                // La primera lectura buena lo limpia.
                $this->limpiarSinFormato($juzgado);
            }
            $juzgado->save();
        }
        $this->sumar('estadosLeidos', $leidos);
        $this->sumar('estadosIncompletos', $incompletos);
        $this->sumar('filasSeguidas', $filas);
        $this->sumar('casosPrioritaria', $prioritaria);

        // Un prefijo que dejó de servir da cero resultados en silencio: si el último estado leído
        // es de hace más de DespachoPortal::DIAS_PREFIJO_VENCIDO días hábiles (o nunca), sus casos van también
        // por radicado.
        $viejo = ! $sinFormato && ! $problema && $this->prefijoViejo($juzgado);
        if ($viejo) {
            $this->sumar('prefijoSinResultados');
            $this->porRadicado($directorio, $juzgado);
        }

        // Resultado del día del juzgado (verificación de las 09:00). Los problemas ya lo registraron.
        if (! $problema) {
            $this->resultado(match (true) {
                $leidos > 0 || $juzgado->ultimo_estado_fecha?->format('Y-m-d') === $this->dia => EstadosDelDia::LEIDO,
                $sinFormato => EstadosDelDia::SIN_FORMATO,
                $viejo => EstadosDelDia::PREFIJO_VIEJO,
                default => EstadosDelDia::SIN_ESTADO,
            });
        }
    }

    private function resultado(string $resultado): void
    {
        EstadosDelDia::registrar($this->dia, $this->despachoPortalId, $resultado);
    }

    /** @return list<string> 'Y-m-d': el día y los DIAS_ANTERIORES hábiles anteriores */
    private function diasABuscar(): array
    {
        $calendario = new CalendarioHabil;
        $d = Carbon::createFromFormat('Y-m-d', $this->dia, (string) config('app.display_timezone'))->startOfDay();
        $dias = [$this->dia];
        for ($i = 0; $i < self::DIAS_ANTERIORES; $i++) {
            $d = $calendario->anteriorHabil($d);
            $dias[] = $d->format('Y-m-d');
        }

        return $dias;
    }

    private function prefijoViejo(DespachoPortal $juzgado): bool
    {
        return $juzgado->prefijoVencido(DespachoPortal::limiteVigencia($this->dia));
    }

    /**
     * Resultados con el prefijo exacto y uno de los días buscados (el estado puede subirse tarde
     * o llevar en el título la fecha en que se generó): el principal y, si no trae nada en
     * ningún día, los alternos en orden. El alterno que lo encuentra pasa a principal (el
     * anterior queda primero entre los alternos).
     *
     * @param  list<string>  $dias  'Y-m-d'
     * @return list<ResultadoPortal>
     */
    private function buscar(ClientePortal $portal, DespachoPortal $juzgado, array $dias): array
    {
        $zona = (string) config('app.display_timezone');
        $principal = (string) $juzgado->prefijo_portal;
        $alternos = array_values(array_filter((array) $juzgado->prefijos_alternos, fn ($p) => is_string($p) && trim($p) !== '' && $p !== $principal));
        foreach (array_merge([$principal], $alternos) as $prefijo) {
            $resultados = [];
            foreach ($dias as $dia) {
                foreach ($portal->buscar(PrefijoEstado::consulta($prefijo, Carbon::createFromFormat('Y-m-d', $dia, $zona))) as $r) {
                    if (PrefijoEstado::deTitulo($r->titulo) === ['prefijo' => $prefijo, 'fecha' => $dia]) {
                        $resultados[$r->clave()] ??= $r;
                    }
                }
            }
            if ($resultados === []) {
                continue;
            }
            if ($prefijo !== $principal) {
                $juzgado->forceFill([
                    'prefijo_portal' => $prefijo,
                    'prefijos_alternos' => array_values(array_merge([$principal], array_diff($alternos, [$prefijo]))),
                ])->save();
            }

            return array_values($resultados);
        }

        return [];
    }

    private function yaLeido(ResultadoPortal $res): bool
    {
        [$columna, $id] = $res->columnaIdentidad();

        // Leído entero, o ilegible (lectura_fallida_at): ninguno se vuelve a descargar. Uno leído solo
        // para la carga inicial de un caso (estado_lectura_parcial) se procesa de nuevo.
        return Publicacion::where($columna, $id)
            ->where(fn ($q) => $q->where(fn ($l) => $l->whereNotNull('estado_leido_at')->where('estado_lectura_parcial', false))
                ->orWhereNotNull('lectura_fallida_at'))
            ->exists();
    }

    /** @return array{0: ?string, 1: ?string} url del PDF y texto guardado de la publicación (o null) */
    private function textoGuardado(ResultadoPortal $res): array
    {
        [$columna, $id] = $res->columnaIdentidad();
        $pub = Publicacion::where($columna, $id)->whereNotNull('estado_texto')->first();

        return [$pub?->url_pdf, $pub?->textoEstado()];
    }

    private function marcarSinFormato(DirectorioDespachos $directorio, DespachoPortal $juzgado): void
    {
        if (! $juzgado->sin_formato) {
            $this->sumar('sinFormato'); // el vigente ya lo contó la corrida
        }
        $juzgado->forceFill([
            'sin_formato' => true,
            'sin_formato_desde' => $juzgado->sin_formato ? ($juzgado->sin_formato_desde ?? now()) : now(),
            'sin_formato_confirmado_at' => now(),
        ])->save();
        Log::warning('Corrida de estados: el estado del juzgado no tiene el formato de Justicia XXI; sus casos se revisan por radicado.', ['despacho_portal_id' => $juzgado->id]);
        $this->resultado(EstadosDelDia::SIN_FORMATO);
        $this->porRadicado($directorio, $juzgado);
    }

    private function limpiarSinFormato(DespachoPortal $juzgado): void
    {
        $juzgado->forceFill(['sin_formato' => false, 'sin_formato_desde' => null, 'sin_formato_confirmado_at' => null]);
    }

    private function fallo(DirectorioDespachos $directorio, DespachoPortal $juzgado, string $paso, ErrorFuente $e): void
    {
        Log::warning("Corrida de estados: falló la {$paso} del estado; los casos del juzgado se revisan por radicado.", [
            'despacho_portal_id' => $juzgado->id, 'tipo' => $e->tipo, 'mensaje' => $e->getMessage(),
        ]);
        $this->sumar('fallidos');
        $this->resultado(EstadosDelDia::FALLIDO);
        $this->porRadicado($directorio, $juzgado);
    }

    private function porRadicado(DirectorioDespachos $directorio, DespachoPortal $juzgado): void
    {
        $this->sumar('porRadicado', count(ColasEstados::porRadicado($directorio->casosDeDespacho($juzgado->despacho_nombre))));
    }

    private function sumar(string $campo, int $n = 1): void
    {
        ResumenCorrida::sumar($this->corridaId, $campo, $n);
    }

    /** Sube memory_limit a MEMORIA_MINIMA si es menor (nunca lo baja); el hosting puede negarlo. */
    public static function asegurarMemoria(): void
    {
        $actual = self::bytes((string) ini_get('memory_limit'));
        if ($actual !== -1 && $actual < self::bytes(self::MEMORIA_MINIMA)) {
            if (@ini_set('memory_limit', self::MEMORIA_MINIMA) === false) {
                Log::info('Corrida de estados: no se pudo subir memory_limit.', ['memory_limit' => ini_get('memory_limit')]);
            }
        }
    }

    private static function bytes(string $valor): int
    {
        $valor = trim($valor);
        if ($valor === '' || $valor === '-1') {
            return -1;
        }
        $n = (int) $valor;

        return match (strtolower(substr($valor, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
