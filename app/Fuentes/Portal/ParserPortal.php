<?php

namespace App\Fuentes\Portal;

use App\Fuentes\Cpnu\ErrorFuente;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Str;

/** Traduce el HTML del portal (Liferay) a objetos simples. Sin I/O. */
class ParserPortal
{
    public const BASE = 'https://publicacionesprocesales.ramajudicial.gov.co';

    private string $base;

    public function __construct(string $base = self::BASE)
    {
        $this->base = rtrim($base, '/');
    }

    private const MESES = [
        'ene' => 1, 'enero' => 1, 'feb' => 2, 'febrero' => 2, 'mar' => 3, 'marzo' => 3,
        'abr' => 4, 'abril' => 4, 'may' => 5, 'mayo' => 5, 'jun' => 6, 'junio' => 6,
        'jul' => 7, 'julio' => 7, 'ago' => 8, 'agosto' => 8, 'sep' => 9, 'sept' => 9, 'septiembre' => 9,
        'oct' => 10, 'octubre' => 10, 'nov' => 11, 'noviembre' => 11, 'dic' => 12, 'diciembre' => 12,
    ];

    private const PALABRAS_PROVIDENCIA = 'auto|sentencia|providencia|decide|admite|fija|traslado|requiere|resuelve|mandamiento|concede';

    /**
     * @return array{total: ?int, resultados: list<ResultadoPortal>}
     *
     * En una página posterior a la primera, un total sin resultados es el fin de la lista, no un error.
     *
     * @throws ErrorFuente formato, si la página no tiene resultados ni un marcador reconocible, o un enlace es de otro host
     */
    public function parsearBusqueda(string $html, bool $paginaPosterior = false): array
    {
        $xp = new DOMXPath($this->documento($html));
        $items = $xp->query("//ul[contains(concat(' ', normalize-space(@class), ' '), ' list-group ')]/li[contains(concat(' ', normalize-space(@class), ' '), ' list-group-item ') and not(contains(concat(' ', normalize-space(@class), ' '), ' lfr-template '))]");

        $resultados = [];
        foreach ($items as $li) {
            $resultados[] = $this->resultado($xp, $li);
        }

        // Texto fuera de los resultados: allí está "N resultados" o el mensaje de vacío.
        $fuera = '';
        foreach ($xp->query("//body//text()[not(ancestor::li[contains(concat(' ', normalize-space(@class), ' '), ' list-group-item ')]) and not(ancestor::script) and not(ancestor::style)]") as $t) {
            $fuera .= ' '.$t->nodeValue;
        }
        $fuera = $this->limpiar($fuera);

        $total = preg_match('/(\d[\d.]*)\s+(?:resultados?|results?)\b/iu', $fuera, $m) ? (int) str_replace('.', '', $m[1]) : null;
        $sinResultados = preg_match('/no se encontraron|no se ha encontrado ning[uú]n resultado|no hay resultados|sin resultados/iu', $fuera) === 1;

        if ($resultados === []) {
            if ($sinResultados || $total === 0 || ($paginaPosterior && $total !== null)) {
                return ['total' => 0, 'resultados' => []];
            }
            throw new ErrorFuente(ErrorFuente::FORMATO, $total !== null
                ? "El portal reporta {$total} resultados pero la página no tiene la estructura esperada (li.list-group-item)."
                : 'La página del portal no tiene resultados ni un marcador de resultados reconocible.', 'portal');
        }

        return ['total' => $total, 'resultados' => $resultados];
    }

    /**
     * 'estado' si el título empieza por "Estado"; 'providencia' si el título o el extracto traen el
     * radicado (completo o abreviado 'AAAA-NNNNN') o una palabra de providencia; si no, 'otro'.
     */
    public function clasificar(string $titulo, ?string $extracto = null, ?string $radicado23 = null): string
    {
        if (preg_match('/^\s*estado\b/iu', $titulo)) {
            return 'estado';
        }
        $texto = $this->plano($titulo.' '.$extracto);
        if ($radicado23 !== null && preg_match('/^\d{23}$/', $radicado23)) {
            $corto = substr($radicado23, 12, 4).'-'.substr($radicado23, 16, 5);
            if (str_contains($texto, $radicado23) || str_contains($texto, $corto)) {
                return 'providencia';
            }
        }

        return preg_match('/\b('.self::PALABRAS_PROVIDENCIA.')\b/', $texto) ? 'providencia' : 'otro';
    }

    /** Dígitos tras "ESTADO", "Estado No." o "No." (se conservan ceros a la izquierda). */
    public function numeroEstado(string $titulo): ?string
    {
        return preg_match('/^\s*estado\s*(?:n(?:ro|o|[°º])?\.?)?\s*(\d+)/iu', $titulo, $m) ? $m[1] : null;
    }

    /** Fecha de fijación (Y-m-d) escrita en el título; el sufijo `_dd-mm-aaaa` prevalece. */
    public function fechaFijacionDeEstado(string $titulo): ?string
    {
        $t = $this->plano(preg_replace('/\.pdf$/i', '', $titulo));
        $meses = implode('|', array_keys(self::MESES));

        if (preg_match('/_(\d{1,2})-(\d{1,2})-(\d{4})$/', $t, $m)) {
            return $this->fecha((int) $m[3], (int) $m[2], (int) $m[1]);
        }
        if (preg_match("/\\b(\\d{1,2})[\\s-]+(?:de\\s+)?({$meses})\\b[\\s-]+(?:de\\s+)?(\\d{4})\\b/", $t, $m)) {
            return $this->fecha((int) $m[3], self::MESES[$m[2]], (int) $m[1]);
        }
        if (preg_match("/\\b({$meses})\\s+(\\d{1,2})\\s+de\\s+(\\d{4})\\b/", $t, $m)) {
            return $this->fecha((int) $m[3], self::MESES[$m[1]], (int) $m[2]);
        }
        if (preg_match('/\b(\d{1,2})-(\d{1,2})-(\d{4})\b/', $t, $m)) {
            return $this->fecha((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    /** Primer enlace `/documents/...` del portal que no sea imagen, absoluto y sin previewFileIndex. */
    public function pdfDeVista(string $html): ?string
    {
        $html = html_entity_decode(str_replace(['\\x3d', '\\x26', '\\x3D', '\\x3A', '\\x2F', '\\/', '\\u003d', '\\u0026'], ['=', '&', '=', ':', '/', '/', '=', '&'], $html), ENT_QUOTES | ENT_HTML5);
        if (! preg_match_all('#(?:https?:)?//[^/"\'\s<>\\\\]+/documents/[^"\'\s<>\\\\]+|/documents/[^"\'\s<>\\\\]+#i', $html, $m)) {
            return null;
        }
        foreach ($m[0] as $enlace) {
            try {
                $url = $this->resolver($enlace);
            } catch (ErrorFuente) {
                continue; // otro host: se ignora
            }
            $url = preg_replace(['/\?previewFileIndex(?:=|%3D)[^&]*&?/i', '/(?:&|%26)previewFileIndex(?:=|%3D)[^&]*/i'], ['?', ''], $url);
            $url = rtrim($url, '?&');
            $ruta = (string) parse_url($url, PHP_URL_PATH);
            if (preg_match('#\.(png|jpe?g|gif|svg|ico|webp)$#i', $ruta) || preg_match('#\.(png|jpe?g|gif|svg|ico|webp)/#i', $ruta) || str_contains($ruta, '/image/')) {
                continue;
            }

            return $url;
        }

        return null;
    }

    /**
     * Absolutiza un enlace respecto del portal. Solo se aceptan enlaces del host del portal.
     *
     * @throws ErrorFuente formato, si el enlace apunta a otro host
     */
    private function resolver(string $href): string
    {
        $href = trim($href);
        if (preg_match('#^(?:https?:)?//#i', $href)) {
            $absoluta = str_starts_with($href, '//') ? 'https:'.$href : $href;
            $host = strtolower((string) parse_url($absoluta, PHP_URL_HOST));
            if ($host === '' || $host !== strtolower((string) parse_url($this->base, PHP_URL_HOST))) {
                throw new ErrorFuente(ErrorFuente::FORMATO, "Enlace del portal fuera del host esperado: {$href}", 'portal');
            }

            return $absoluta;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            throw new ErrorFuente(ErrorFuente::FORMATO, "Enlace del portal con esquema no permitido: {$href}", 'portal');
        }

        return $this->base.'/'.ltrim($href, '/');
    }

    private function resultado(DOMXPath $xp, DOMNode $li): ResultadoPortal
    {
        $a = $xp->query('.//h4//a', $li)->item(0);
        $href = $a?->attributes?->getNamedItem('href')?->nodeValue;
        if ($a === null || $href === null) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'Resultado del portal sin título/enlace.', 'portal');
        }
        // Documento: fileEntryId (directo o dentro de la redirección codificada).
        $fileEntryId = preg_match('/(?:^|[?&_])fileEntryId(?:=|%3D)(\d+)/i', $href, $m)
            || preg_match('/(?:%26|%3F)fileEntryId%3D(\d+)/i', $href, $m) ? (int) $m[1] : null;
        // "Artículo de contenido web": vista view_content.jsp con _assetEntryId y _type=content.
        $assetEntryId = preg_match('/(?:^|[?&_])assetEntryId=(\d+)/i', $href, $m) ? (int) $m[1] : null;
        $esContenido = $assetEntryId !== null && preg_match('/(?:^|[?&_])type=content(?:&|$)/i', $href) === 1;
        if ($fileEntryId !== null && $assetEntryId !== null || $fileEntryId === null && ! $esContenido) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'Resultado del portal sin una identidad reconocible (fileEntryId, o assetEntryId de contenido web).', 'portal');
        }
        $titulo = $this->limpiar($a->textContent);

        $h6 = $xp->query(".//h6[contains(concat(' ', normalize-space(@class), ' '), ' text-default ') and not(contains(concat(' ', normalize-space(@class), ' '), ' search-document-content '))]", $li)->item(0);
        $autor = null;
        $subida = null;
        if ($h6 !== null) {
            // Documento: "Por X el día …"; contenido web: "Artículo de contenido web · Por X el día …".
            $texto = $this->limpiar($h6->textContent);
            if (preg_match('/Por\s+(.+?)\s+el d[ií]a\s+(\d{1,2})-([[:alpha:]]+)\.?-(\d{4})\s+(\d{1,2}):(\d{2})/iu', $texto, $m)) {
                $autor = $m[1];
                $subida = $this->subida((int) $m[4], mb_strtolower($m[3]), (int) $m[2], (int) $m[5], (int) $m[6]);
            } elseif (preg_match('/Por\s+(.+?)(?:\s+el d[ií]a\b|$)/iu', $texto, $m)) {
                $autor = $m[1];
            }
        }

        $ex = $xp->query(".//h6[contains(concat(' ', normalize-space(@class), ' '), ' search-document-content ')]", $li)->item(0);
        $extracto = $ex !== null ? $this->limpiar($ex->textContent) : null;

        return new ResultadoPortal(
            $fileEntryId,
            $titulo,
            $subida,
            $autor === '' ? null : $autor,
            $extracto === '' ? null : $extracto,
            $this->resolver($href),
            $esContenido ? $assetEntryId : null,
            $esContenido,
        );
    }

    /** La hora del portal es de Bogotá (UTC-5, sin horario de verano); se guarda en UTC. */
    private function subida(int $anio, string $mes, int $dia, int $hora, int $min): ?DateTimeImmutable
    {
        $n = self::MESES[Str::ascii($mes)] ?? null;
        if ($n === null || ! checkdate($n, $dia, $anio) || $hora > 23 || $min > 59) {
            return null;
        }
        $local = new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', $anio, $n, $dia, $hora, $min), new DateTimeZone('America/Bogota'));

        return $local->setTimezone(new DateTimeZone('UTC'));
    }

    private function fecha(int $anio, int $mes, int $dia): ?string
    {
        return checkdate($mes, $dia, $anio) ? sprintf('%04d-%02d-%02d', $anio, $mes, $dia) : null;
    }

    /** Minúsculas, sin tildes. */
    private function plano(string $s): string
    {
        return mb_strtolower(Str::ascii($s));
    }

    private function limpiar(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace("\u{A0}", ' ', $s)));
    }

    private function documento(string $html): DOMDocument
    {
        $dom = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $dom;
    }
}
