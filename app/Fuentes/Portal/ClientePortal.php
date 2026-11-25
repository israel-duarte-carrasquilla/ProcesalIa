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

    public function __construct(private readonly ParserPortal $parser = new ParserPortal) {}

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

        for ($pagina = 1; $pagina <= $paginas; $pagina++) {
            $html = $this->pedir('/web/publicaciones-procesales/search', [
                'q' => $radicado23, 'delta' => $delta, 'start' => $pagina,
            ]);
            $p = $this->parser->parsearBusqueda($html);
            if ($p['resultados'] === []) {
                break;
            }
            if ($pagina === 1 && $p['total'] !== null) {
                $paginas = max(1, (int) ceil($p['total'] / $delta));
                if ($paginas > $max) {
                    throw new ErrorFuente(ErrorFuente::FORMATO, "El portal reporta demasiadas páginas ({$paginas}).", self::FUENTE);
                }
            } elseif ($pagina === 1) {
                $paginas = $max;
            }
            foreach ($p['resultados'] as $r) {
                if (! isset($vistos[$r->fileEntryId])) {
                    $vistos[$r->fileEntryId] = true;
                    $out[] = $r;
                }
            }
        }

        return $out;
    }

    /** URL absoluta del PDF de la vista (primer enlace `/documents/` que no es imagen), o null. */
    public function urlPdf(ResultadoPortal $r): ?string
    {
        return $this->parser->pdfDeVista($this->pedir($r->urlVista));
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
                $resp = $http->get($url, $query);
                $error = null;
            } catch (ConnectionException $e) {
                $resp = null;
                $error = new ErrorFuente(ErrorFuente::RED, 'No se pudo conectar con el portal: '.$e->getMessage(), self::FUENTE, $e);
            }

            if ($resp instanceof Response) {
                if ($resp->successful()) {
                    return $resp->body();
                }
                $error = new ErrorFuente(ErrorFuente::HTTP, "El portal respondió HTTP {$resp->status()}", self::FUENTE);
                $reintentable = $resp->status() >= 500;
            }

            if (! $reintentable || $intento >= $reintentos) {
                throw $error;
            }
            usleep($espera * (3 ** $intento) * 1000);
        }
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
