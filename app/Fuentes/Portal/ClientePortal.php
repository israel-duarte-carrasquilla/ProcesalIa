<?php

namespace App\Fuentes\Portal;

use App\Fuentes\Cpnu\ErrorFuente;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente del portal de Publicaciones Procesales (Rama Judicial).
 * Solo habla con la fuente; no toca la base de datos. Buscar siempre por radicado:
 * las búsquedas genéricas pueden tardar más de 60 s.
 */
class ClientePortal
{
    private const FUENTE = 'portal';

    private bool $hizoPeticion = false;

    public function __construct(private readonly ?ParserPortal $parserInyectado = null) {}

    private function parser(): ParserPortal
    {
        return $this->parserInyectado ?? new ParserPortal((string) config('fuentes.portal.base'));
    }

    /**
     * Todos los resultados de un radicado, recorriendo todas las páginas.
     *
     * @return list<ResultadoPortal>
     */
    public function buscar(string $radicado23): array
    {
        $delta = max(1, (int) config('fuentes.portal.delta', 20));
        $max = (int) config('fuentes.portal.max_paginas', 50);
        $vistos = [];
        $out = [];
        $paginas = 1;
        $sinTotal = false;
        $terminoVacia = false;

        for ($pagina = 1; $pagina <= $paginas; $pagina++) {
            $html = $this->pedir('/web/publicaciones-procesales/search', [
                'q' => $radicado23, 'delta' => $delta, 'start' => $pagina,
            ]);
            $p = $this->parser()->parsearBusqueda($html, $pagina > 1);
            if ($p['resultados'] === []) {
                $terminoVacia = true;
                break;
            }
            if ($pagina === 1 && $p['total'] !== null) {
                $paginas = max(1, (int) ceil($p['total'] / $delta));
                if ($paginas > $max) {
                    throw new ErrorFuente(ErrorFuente::FORMATO, "El portal reporta demasiadas páginas ({$paginas}).", self::FUENTE);
                }
            } elseif ($pagina === 1) {
                $paginas = $max;
                $sinTotal = true;
            }
            foreach ($p['resultados'] as $r) {
                if (! isset($vistos[$r->clave()])) {
                    $vistos[$r->clave()] = true;
                    $out[] = $r;
                }
            }
        }

        if ($sinTotal && ! $terminoVacia) {
            throw new ErrorFuente(ErrorFuente::FORMATO, "El portal no informó el total y se alcanzó el tope de {$max} páginas.", self::FUENTE);
        }

        return $out;
    }

    /**
     * URL absoluta del PDF de la vista (primer enlace `/documents/` que no es imagen), o null.
     * Un contenido web no tiene PDF: null sin ninguna petición.
     */
    public function urlPdf(ResultadoPortal $r): ?string
    {
        if ($r->esContenidoWeb) {
            return null;
        }

        return $this->parser()->pdfDeVista($this->pedir($r->urlVista));
    }

    private function pedir(string $urlOruta, array $query = []): string
    {
        $reintentos = (int) config('fuentes.portal.reintentos', 2);
        $espera = (int) config('fuentes.portal.reintento_ms', 500);
        $this->pausar();

        for ($intento = 0; ; $intento++) {
            $reintentable = true;
            try {
                $http = Http::connectTimeout((int) config('fuentes.portal.timeout_conexion'))
                    ->timeout((int) config('fuentes.portal.timeout'))
                    ->withUserAgent((string) config('fuentes.portal.user_agent'));
                $url = str_starts_with($urlOruta, 'http') ? $urlOruta : rtrim((string) config('fuentes.portal.base'), '/').$urlOruta;
                // La vista find_file_entry?p_l_id=…&fileEntryId=… se pedía sin parámetros (404).
                [$url, $q] = self::unirQuery($url, $query);
                $resp = $q === [] ? $http->get($url) : $http->get($url, $q);
                $error = null;
            } catch (ConnectionException $e) {
                $resp = null;
                $error = new ErrorFuente(ErrorFuente::RED, 'No se pudo conectar con el portal: '.$e->getMessage(), self::FUENTE, $e);
            }

            if ($resp instanceof Response) {
                if ($resp->successful()) {
                    return $resp->body();
                }
                $error = new ErrorFuente(ErrorFuente::HTTP, "El portal respondió HTTP {$resp->status()}", self::FUENTE, httpStatus: $resp->status());
                $reintentable = $resp->status() >= 500;
            }

            if (! $reintentable || $intento >= $reintentos) {
                throw $error;
            }
            usleep($espera * (3 ** $intento) * 1000);
        }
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

    private function pausar(): void
    {
        $ms = (int) config('fuentes.portal.pausa_ms', 0);
        if ($this->hizoPeticion && $ms > 0) {
            usleep($ms * 1000);
        }
        $this->hizoPeticion = true;
    }
}
