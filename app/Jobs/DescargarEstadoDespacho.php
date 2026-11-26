<?php

namespace App\Jobs;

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
use App\Recoleccion\RegistradorEstado;
use App\Recoleccion\ResumenCorrida;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Estado del día de UN juzgado (Plan 2c, Task 3): búsqueda exacta "<prefijo>_DD-MM-AAAA" en el
 * portal (si no trae nada, cada prefijo alterno en orden; el que lo encuentra pasa a principal),
 * y por cada resultado de ese día y de ese prefijo aún no leído: vista → PDF → texto → lector →
 * RegistradorEstado. Los casos que aparecen van a la cola prioritaria.
 *
 * Nunca se pierde un caso: si el PDF no es de Justicia XXI (lector vacío, texto ilegible o una
 * bomba que TextoPdf corta), el juzgado queda sin_formato y sus casos van a revisión por
 * radicado; si falla la búsqueda o la descarga, sus casos van por radicado en esta corrida.
 *
 * Un estado ya leído (publicaciones.estado_leido_at) no se vuelve a descargar; las corridas
 * siguientes del día solo leen los estados nuevos (hay suplementarios).
 *
 * Un intento, 120 s, failOnTimeout (un PDF hostil lento no retiene al worker; el worker de
 * producción vive unos 290 s).
 */
class DescargarEstadoDespacho implements ShouldQueue
{
    use Queueable;

    /** Memoria mínima para pdfparser (unas 38 veces lo decodificado; TextoPdf lo acota a 8 MB). */
    public const MEMORIA_MINIMA = '384M';

    public int $timeout = 120;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * @param  string  $dia  'Y-m-d', día de Bogotá
     * @param  ?string  $corridaId  para sumar los conteos de la corrida (ResumenCorrida)
     */
    public function __construct(public int $despachoPortalId, public string $dia, public ?string $corridaId = null)
    {
        $this->onQueue((string) config('fuentes.recoleccion.cola', 'recoleccion'));
    }

    public function handle(ClientePortal $portal, TextoPdf $textoPdf, LectorEstadoJusticiaXxi $lector, RegistradorEstado $registrador, DirectorioDespachos $directorio): void
    {
        try {
            $this->procesar($portal, $textoPdf, $lector, $registrador, $directorio);
        } catch (Throwable $e) {
            // Error inesperado: los casos del juzgado no se pierden, van por radicado.
            $this->sumar('fallidos');
            $this->casosPorRadicado($directorio);
            throw $e;
        }
    }

    /** Timeout (failOnTimeout) u otra falla en la cola: sus casos van por radicado (sin duplicar). */
    public function failed(?Throwable $e = null): void
    {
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
        $juzgado->forceFill(['ultimo_intento_at' => now()])->save();
        if ($juzgado->sin_formato) {
            $this->porRadicado($directorio, $juzgado);

            return;
        }
        $dia = Carbon::createFromFormat('Y-m-d', $this->dia, (string) config('app.display_timezone'))->startOfDay();

        try {
            $resultados = $this->buscar($portal, $juzgado, $dia);
        } catch (ErrorFuente $e) {
            $this->fallo($directorio, $juzgado, 'búsqueda', $e);

            return;
        }
        $this->sumar('estadosEncontrados', count($resultados));

        $leidos = 0;
        $filas = 0;
        $incompletos = 0;
        $casos = [];
        foreach ($resultados as $res) {
            if ($this->yaLeido($res)) {
                continue;
            }
            try {
                $url = $portal->urlPdf($res) ?? throw new ErrorFuente(ErrorFuente::FORMATO, 'La vista no trae el PDF.', 'portal');
                $bytes = $portal->descargarPdf($url);
            } catch (ErrorFuente $e) {
                $this->fallo($directorio, $juzgado, 'descarga', $e);

                break;
            }
            try {
                $estados = $lector->leer($textoPdf->extraer($bytes));
            } catch (ErrorFuente $e) {
                $estados = [];
            }
            unset($bytes);
            if ($estados === []) {
                $this->sinFormato($directorio, $juzgado);

                break;
            }

            $r = $registrador->registrar($res, $url, $estados, $juzgado, $this->dia);
            $leidos++;
            $filas += $r['filas'];
            $incompletos += $r['incompletos'] > 0 ? 1 : 0;
            $casos = array_merge($casos, $r['casos']);
        }

        if ($leidos > 0) {
            $juzgado->forceFill(['ultimo_estado_fecha' => $this->dia])->save();
        }
        $this->sumar('estadosLeidos', $leidos);
        $this->sumar('estadosIncompletos', $incompletos);
        $this->sumar('filasSeguidas', $filas);
        $this->sumar('casosPrioritaria', count(ColasEstados::prioritaria($casos, $this->dia)));
    }

    /**
     * Resultados de ese día con el prefijo exacto: el principal y, si no trae nada, los
     * alternos en orden. El alterno que lo encuentra pasa a principal (el anterior queda
     * primero entre los alternos).
     *
     * @return list<ResultadoPortal>
     */
    private function buscar(ClientePortal $portal, DespachoPortal $juzgado, Carbon $dia): array
    {
        $principal = (string) $juzgado->prefijo_portal;
        $alternos = array_values(array_filter((array) $juzgado->prefijos_alternos, fn ($p) => is_string($p) && trim($p) !== '' && $p !== $principal));
        foreach (array_merge([$principal], $alternos) as $prefijo) {
            $resultados = array_values(array_filter(
                $portal->buscar(PrefijoEstado::consulta($prefijo, $dia)),
                fn (ResultadoPortal $r) => PrefijoEstado::deTitulo($r->titulo) === ['prefijo' => $prefijo, 'fecha' => $this->dia],
            ));
            if ($resultados === []) {
                continue;
            }
            if ($prefijo !== $principal) {
                $juzgado->forceFill([
                    'prefijo_portal' => $prefijo,
                    'prefijos_alternos' => array_values(array_merge([$principal], array_diff($alternos, [$prefijo]))),
                ])->save();
            }

            return $resultados;
        }

        return [];
    }

    private function yaLeido(ResultadoPortal $res): bool
    {
        [$columna, $id] = $res->columnaIdentidad();

        return Publicacion::where($columna, $id)->whereNotNull('estado_leido_at')->exists();
    }

    private function sinFormato(DirectorioDespachos $directorio, DespachoPortal $juzgado): void
    {
        $juzgado->forceFill(['sin_formato' => true, 'sin_formato_desde' => $juzgado->sin_formato_desde ?? now()])->save();
        Log::warning('Corrida de estados: el estado del juzgado no tiene el formato de Justicia XXI; sus casos se revisan por radicado.', ['despacho_portal_id' => $juzgado->id]);
        $this->sumar('sinFormato');
        $this->porRadicado($directorio, $juzgado);
    }

    private function fallo(DirectorioDespachos $directorio, DespachoPortal $juzgado, string $paso, ErrorFuente $e): void
    {
        Log::warning("Corrida de estados: falló la {$paso} del estado; los casos del juzgado se revisan por radicado.", [
            'despacho_portal_id' => $juzgado->id, 'tipo' => $e->tipo, 'mensaje' => $e->getMessage(),
        ]);
        $this->sumar('fallidos');
        $this->porRadicado($directorio, $juzgado);
    }

    private function porRadicado(DirectorioDespachos $directorio, DespachoPortal $juzgado): void
    {
        $this->sumar('porRadicado', count(ColasEstados::porRadicado($directorio->casosDeDespacho($juzgado->despacho_nombre), $this->dia)));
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
