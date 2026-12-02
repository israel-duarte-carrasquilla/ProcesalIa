<?php

namespace App\Fuentes\Cpnu;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la Consulta de Procesos Nacional Unificada (Rama Judicial).
 * Solo habla con la fuente; no toca la base de datos.
 */
class ClienteCpnu
{
    /** @return list<ProcesoCpnu> */
    public function buscarPorRadicado(string $radicado23): array
    {
        $procesos = [];
        $pagina = 1;
        do {
            $r = $this->pedir('/Procesos/Consulta/NumeroRadicacion', [
                'numero' => $radicado23, 'SoloActivos' => 'false', 'pagina' => $pagina,
            ], vacioEn404: true);
            if ($r === null) {
                return $procesos;
            }
            $lista = $r['procesos'] ?? [];
            // Un cambio de estructura de la fuente es un error de formato, no un fallo interno.
            $procesos = [...$procesos, ...$this->formato(fn () => array_map(fn ($p) => ProcesoCpnu::desdeArray($p), $lista))];
            if ($lista === []) {
                break;
            }
            $total = $this->totalPaginas($r);
            $pagina++;
        } while ($pagina <= $total);

        return $procesos;
    }

    public function detalle(int $idProceso): DetalleCpnu
    {
        return $this->formato(fn () => DetalleCpnu::desdeArray($this->pedir("/Proceso/Detalle/{$idProceso}")));
    }

    /** @return list<SujetoCpnu> */
    public function sujetos(int $idProceso): array
    {
        $out = [];
        $pagina = 1;
        do {
            $r = $this->pedir("/Proceso/Sujetos/{$idProceso}", ['pagina' => $pagina]);
            $lista = $r['sujetos'] ?? [];
            $out = array_merge($out, $this->formato(
                fn () => array_map(SujetoCpnu::desdeArray(...), $lista)
            ));
            if ($lista === []) {
                break;
            }
            $total = $this->totalPaginas($r);
            $pagina++;
        } while ($pagina <= $total);

        return $out;
    }

    /**
     * Actuaciones nuevas (la fuente las da en orden descendente, 40 por página).
     * Con $ultimoIdConocido se detiene al verlo y no lo incluye; con null trae todas.
     * Se deduplica por idRegActuacion (la paginación puede desplazarse entre peticiones).
     */
    public function actuacionesHasta(int $idProceso, ?int $ultimoIdConocido): ResultadoActuaciones
    {
        $nuevas = [];
        $resto = [];
        $vistos = [];
        $encontro = $ultimoIdConocido === null;
        $pagina = 1;
        do {
            $r = $this->pedir("/Proceso/Actuaciones/{$idProceso}", ['pagina' => $pagina]);
            $total = $this->totalPaginas($r);
            $lista = $r['actuaciones'] ?? [];
            foreach ($lista as $a) {
                $act = $this->formato(fn () => ActuacionCpnu::desdeArray($a));
                if (! $encontro && $act->idRegActuacion === $ultimoIdConocido) {
                    // Se termina de leer esta página (ya descargada, sin costo): debajo puede venir
                    // una registrada tarde con fecha vieja. No se pide la siguiente.
                    $encontro = true;

                    continue;
                }
                if (isset($vistos[$act->idRegActuacion])) {
                    continue;
                }
                $vistos[$act->idRegActuacion] = true;
                if ($encontro && $ultimoIdConocido !== null) {
                    $resto[] = $act;
                } else {
                    $nuevas[] = $act;
                }
            }
            if ($lista === [] || ($encontro && $ultimoIdConocido !== null)) {
                break;
            }
            $pagina++;
        } while ($pagina <= $total);

        return new ResultadoActuaciones(array_reverse($nuevas), $encontro, array_reverse($resto));
    }

    /**
     * Documentos (PDF) de una actuación; 404 o lista vacía => [].
     *
     * @return list<DocumentoCpnu>
     */
    public function documentosActuacion(int $idRegActuacion): array
    {
        $r = $this->pedir("/Proceso/DocumentosActuacion/{$idRegActuacion}", vacioEn404: true, textoVacio: null);
        if ($r === null || $r === []) {
            return [];
        }
        if (! array_is_list($r)) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'CPNU devolvió documentos que no son una lista.');
        }

        return $this->formato(fn () => array_map(DocumentoCpnu::desdeArray(...), $r));
    }

    /** URL de descarga del PDF (application/pdf); no hace ninguna petición. */
    public function urlDescarga(int $idRegDocumento): string
    {
        return rtrim((string) config('fuentes.cpnu.base'), '/')."/Descarga/Documento/{$idRegDocumento}";
    }

    /** Total de páginas (mínimo 1) con tope duro configurable. */
    private function totalPaginas(array $r): int
    {
        $total = max(1, (int) ($r['paginacion']['cantidadPaginas'] ?? 1));
        if ($total > (int) config('fuentes.cpnu.max_paginas', 200)) {
            throw new ErrorFuente(ErrorFuente::FORMATO, "CPNU reporta demasiadas páginas ({$total}).");
        }

        return $total;
    }

    /** Convierte errores de estructura inesperada en ErrorFuente(formato). */
    private function formato(callable $f): mixed
    {
        try {
            return $f();
        } catch (ErrorFuente $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'Respuesta de CPNU con estructura inesperada: '.$e->getMessage(), 'cpnu', $e);
        }
    }

    /**
     * @return array<int|string, mixed>|null null solo si $vacioEn404 y la fuente responde 404 (con $textoVacio, si se da)
     */
    private function pedir(string $ruta, array $query = [], bool $vacioEn404 = false, ?string $textoVacio = 'No se encontraron'): ?array
    {
        $reintentos = (int) config('fuentes.cpnu.reintentos', 2);
        $espera = (int) config('fuentes.cpnu.reintento_ms', 500);

        for ($intento = 0; ; $intento++) {
            $reintentable = true;
            // Cada intento (también los reintentos) respeta la pausa compartida (RitmoCpnu).
            RitmoCpnu::esperar();
            $t0 = hrtime(true);
            $latencia = null;
            try {
                $http = Http::baseUrl(config('fuentes.cpnu.base'))
                    ->connectTimeout((int) config('fuentes.cpnu.timeout_conexion'))
                    ->timeout((int) config('fuentes.cpnu.timeout'))
                    ->withUserAgent((string) config('fuentes.cpnu.user_agent'))
                    ->acceptJson();
                [$url, $q] = self::unirQuery($ruta, $query);
                $resp = $q === [] ? $http->get($url) : $http->get($url, $q);
                $latencia = (int) round((hrtime(true) - $t0) / 1e6);
                $error = null;
            } catch (ConnectionException $e) {
                $resp = null;
                $error = new ErrorFuente(ErrorFuente::RED, 'No se pudo conectar con CPNU: '.$e->getMessage(), 'cpnu', $e);
            } finally {
                // También una falla de conexión cuenta como petición (sin latencia).
                RitmoCpnu::registrarPeticion($latencia);
            }

            if ($resp instanceof Response) {
                if ($resp->successful()) {
                    return $this->decodificar($resp);
                }
                if ($vacioEn404 && $resp->status() === 404
                    && ($textoVacio === null || str_contains($resp->body(), $textoVacio))) {
                    return null;
                }
                if ($resp->status() === 404 && stripos($resp->body(), 'proceso privado') !== false) {
                    throw new ProcesoPrivadoCpnu("CPNU respondió HTTP 404 en {$ruta}: no se puede ver el detalle de un proceso privado");
                }
                $limitado = in_array($resp->status(), [403, 429], true);
                $error = new ErrorFuente($limitado ? ErrorFuente::LIMITADO : ErrorFuente::HTTP, "CPNU respondió HTTP {$resp->status()} en {$ruta}", httpStatus: $resp->status());
                $reintentable = $resp->status() >= 500;
            }

            if (! $reintentable || $intento >= $reintentos) {
                throw $error;
            }
            usleep($espera * (3 ** $intento) * 1000);
        }
    }

    private function decodificar(Response $resp): array
    {
        $json = json_decode($resp->body(), true);
        if (! is_array($json)) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'CPNU devolvió una respuesta que no es JSON válido.');
        }

        return $json;
    }

    /**
     * Guzzle REEMPLAZA la query de la URL con la opción 'query' (aunque sea []): sin query extra
     * se pide la URL tal cual; con ella, se combina con la de la URL (la extra prevalece).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function unirQuery(string $url, array $query): array
    {
        if ($query === [] || ! str_contains($url, '?')) {
            return [$url, $query];
        }
        [$base, $propia] = explode('?', $url, 2);
        parse_str($propia, $previa);

        return [$base, array_merge($previa, $query)];
    }
}
