<?php

namespace App\Fuentes\Portal;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\PausaCompartida;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente del portal de Publicaciones Procesales (Rama Judicial).
 * Solo habla con la fuente; no toca la base de datos. Buscar siempre por radicado o por la frase
 * exacta entre comillas de un estado (PrefijoEstado::consulta()): las búsquedas genéricas
 * pueden tardar más de 60 s.
 */
class ClientePortal
{
    private const FUENTE = 'portal';

    public function __construct(private readonly ?ParserPortal $parserInyectado = null) {}

    private function parser(): ParserPortal
    {
        return $this->parserInyectado ?? new ParserPortal((string) config('fuentes.portal.base'));
    }

    /**
     * Solo la primera página de resultados de una consulta (una petición). Para confirmar un
     * prefijo con la frase exacta sin fecha: basta un título del juzgado, no el listado completo.
     *
     * @return list<ResultadoPortal>
     */
    public function buscarPrimeraPagina(string $consulta): array
    {
        $html = $this->pedir('/web/publicaciones-procesales/search', [
            'q' => $consulta, 'delta' => max(1, (int) config('fuentes.portal.delta', 20)), 'start' => 1,
        ]);

        return array_values($this->parser()->parsearBusqueda($html, false)['resultados']);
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
     * Catálogo de despachos de la portada pública (unos 830 KB): selects de despacho,
     * departamento, entidad y especialidad. Solo la página pública; nunca los endpoints internos.
     *
     * @return array{despachos: array<string, string>, departamentos: array<string, string>, entidades: array<string, string>, especialidades: array<string, string>, descartados: int}
     *
     * @throws ErrorFuente red, http o formato
     */
    public function catalogo(): array
    {
        return (new ParserCatalogoPortal)->parsear($this->pedir('/web/publicaciones-procesales/inicio'));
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

    /**
     * Bytes del PDF de una publicación (p. ej. un estado). Solo URLs absolutas del host del
     * portal (también tras redirecciones), y como mucho $maxBytes: se corta al leer, sin cargar
     * el resto en memoria.
     *
     * @throws ErrorFuente formato (otro host, demasiado grande), http o red
     */
    public function descargarPdf(string $url, int $maxBytes = TextoPdf::MAX_BYTES): string
    {
        $this->exigirHostPortal($url);
        $this->pausar();

        try {
            $t0 = hrtime(true);
            $resp = Http::connectTimeout((int) config('fuentes.portal.timeout_conexion'))
                ->timeout((int) config('fuentes.portal.timeout'))
                ->withUserAgent((string) config('fuentes.portal.user_agent'))
                ->withOptions([
                    'stream' => true,
                    'allow_redirects' => [
                        'max' => 3,
                        'protocols' => ['https', 'http'],
                        'on_redirect' => fn ($req, $res, $uri) => $this->exigirHostPortal((string) $uri),
                    ],
                ])
                ->get($url);
            PausaCompartida::registrar(self::FUENTE, (int) round((hrtime(true) - $t0) / 1e6));
        } catch (ConnectionException $e) {
            PausaCompartida::registrar(self::FUENTE, null);
            throw new ErrorFuente(ErrorFuente::RED, 'No se pudo descargar el PDF del portal: '.$e->getMessage(), self::FUENTE, $e);
        }

        if (! $resp->successful()) {
            throw new ErrorFuente(ErrorFuente::HTTP, "El portal respondió HTTP {$resp->status()} al descargar el PDF", self::FUENTE, httpStatus: $resp->status());
        }
        $declarado = $resp->header('Content-Length');
        if ($declarado !== '' && ctype_digit($declarado) && (int) $declarado > $maxBytes) {
            throw new ErrorFuente(ErrorFuente::FORMATO, "PDF de {$declarado} bytes: supera el máximo de {$maxBytes}.", self::FUENTE);
        }

        $cuerpo = $resp->toPsrResponse()->getBody();
        $bytes = '';
        while (! $cuerpo->eof()) {
            $bytes .= $cuerpo->read(65536);
            if (strlen($bytes) > $maxBytes) {
                $cuerpo->close();
                throw new ErrorFuente(ErrorFuente::FORMATO, "El PDF supera el máximo de {$maxBytes} bytes.", self::FUENTE);
            }
        }

        return $bytes;
    }

    /** @throws ErrorFuente formato, si la URL no es http(s) absoluta del host del portal */
    private function exigirHostPortal(string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $esquema = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $propio = strtolower((string) parse_url((string) config('fuentes.portal.base'), PHP_URL_HOST));
        if ($host === '' || $host !== $propio || ! in_array($esquema, ['https', 'http'], true)) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'URL fuera del host del portal: '.($host !== '' ? $host : $url), self::FUENTE);
        }
    }

    private function pedir(string $urlOruta, array $query = []): string
    {
        // Solo el host del portal (la URL de la vista viene de un resultado de búsqueda).
        if (str_starts_with($urlOruta, 'http')) {
            $this->exigirHostPortal($urlOruta);
        }
        $reintentos = (int) config('fuentes.portal.reintentos', 2);
        $espera = (int) config('fuentes.portal.reintento_ms', 500);

        for ($intento = 0; ; $intento++) {
            $reintentable = true;
            // Cada intento respeta la pausa compartida del portal (todos los workers).
            $this->pausar();
            $t0 = hrtime(true);
            $latencia = null;
            try {
                $http = Http::connectTimeout((int) config('fuentes.portal.timeout_conexion'))
                    ->timeout((int) config('fuentes.portal.timeout'))
                    ->withUserAgent((string) config('fuentes.portal.user_agent'))
                    ->withOptions(['allow_redirects' => [
                        'max' => 3,
                        'protocols' => ['https', 'http'],
                        'on_redirect' => fn ($req, $res, $uri) => $this->exigirHostPortal((string) $uri),
                    ]]);
                $url = str_starts_with($urlOruta, 'http') ? $urlOruta : rtrim((string) config('fuentes.portal.base'), '/').$urlOruta;
                // La vista find_file_entry?p_l_id=…&fileEntryId=… se pedía sin parámetros (404).
                [$url, $q] = self::unirQuery($url, $query);
                $resp = $q === [] ? $http->get($url) : $http->get($url, $q);
                $latencia = (int) round((hrtime(true) - $t0) / 1e6);
                $error = null;
            } catch (ConnectionException $e) {
                $resp = null;
                $error = new ErrorFuente(ErrorFuente::RED, 'No se pudo conectar con el portal: '.$e->getMessage(), self::FUENTE, $e);
            } finally {
                PausaCompartida::registrar(self::FUENTE, $latencia);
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

    /**
     * Pausa PORTAL_PAUSA_MS desde la última petición al portal de cualquier instancia o worker
     * (estados, portal, carga inicial...): PausaCompartida, en la caché.
     */
    private function pausar(): void
    {
        PausaCompartida::esperar(self::FUENTE, (int) config('fuentes.portal.pausa_ms', 0));
    }
}
