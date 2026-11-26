<?php

namespace App\Fuentes\Portal;

use App\Fuentes\Cpnu\ErrorFuente;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Texto de un PDF del portal (p. ej. un estado de Justicia XXI) con smalot/pdfparser, que es PHP
 * puro: el servidor no tiene pdftotext. El texto sale con una línea por renglón o celda y las
 * páginas separadas por una línea vacía (no conserva columnas como `pdftotext -layout`).
 *
 * pdfparser usa unas 38 veces el tamaño decodificado en memoria, y un flujo grande produce un
 * error fatal que no se puede capturar. Por eso, ANTES de entregarle el PDF, se recorren sus flujos
 * y se infla cada FlateDecode por trozos sin guardar el resultado, cortando al pasar los topes.
 */
class TextoPdf
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Tope del tamaño decodificado de cada flujo. */
    public const MAX_BYTES_FLUJO = 2 * 1024 * 1024;

    /** Tope del tamaño decodificado sumando todos los flujos. */
    public const MAX_BYTES_DECODIFICADOS = 8 * 1024 * 1024;

    public const MAX_FLUJOS = 200;

    /**
     * Trozo de entrada para inflar: deflate expande como mucho ~1032:1, así que cada llamada a
     * inflate_add produce a lo sumo ~1 MB.
     */
    private const TROZO = 1024;

    /** Filtros cuya salida no es mayor que su entrada: se cuenta el tamaño crudo. */
    private const FILTROS_SIN_EXPANSION = [
        'ASCIIHexDecode', 'AHx', 'ASCII85Decode', 'A85',
        'DCTDecode', 'DCT', 'JPXDecode', 'CCITTFaxDecode', 'CCF', 'JBIG2Decode', 'Crypt',
    ];

    public function __construct(private readonly int $maxBytes = self::MAX_BYTES) {}

    /**
     * Un PDF sin texto (escaneado) devuelve ''.
     *
     * @throws ErrorFuente formato, si el PDF no es un PDF, supera un tope o no se puede leer
     */
    public function extraer(string $bytesPdf): string
    {
        $tam = strlen($bytesPdf);
        if ($tam > $this->maxBytes) {
            throw $this->error("PDF de {$tam} bytes: supera el tamaño máximo de {$this->maxBytes}.");
        }
        if (! str_starts_with(ltrim(substr($bytesPdf, 0, 1024)), '%PDF-')) {
            throw $this->error('La respuesta no es un PDF.');
        }

        $this->verificarFlujos($bytesPdf);

        $config = new Config;
        $config->setRetainImageContent(false);
        // Respaldo: pdfparser corta cada flujo a este tamaño (ya verificado arriba).
        $config->setDecodeMemoryLimit(self::MAX_BYTES_FLUJO);

        try {
            return (new Parser([], $config))->parseContent($bytesPdf)->getText();
        } catch (Throwable $e) {
            // pdfparser lanza Exception, TypeError o Error según cómo esté dañado el archivo.
            throw new ErrorFuente(ErrorFuente::FORMATO, 'PDF ilegible: '.$e->getMessage(), 'portal', $e);
        }
    }

    /**
     * Recorre cada "<< ... >> stream ... endstream" y suma su tamaño decodificado.
     *
     * @throws ErrorFuente formato, al pasar un tope o con un filtro cuyo tamaño no se puede acotar
     */
    private function verificarFlujos(string $pdf): void
    {
        if (! preg_match_all('/>>\s*stream\r?\n/', $pdf, $m, PREG_OFFSET_CAPTURE)) {
            return;
        }
        if (count($m[0]) > self::MAX_FLUJOS) {
            throw $this->error('El PDF tiene '.count($m[0]).' flujos; el máximo es '.self::MAX_FLUJOS.'.');
        }

        $total = 0;
        foreach ($m[0] as [$marca, $pos]) {
            $inicio = $pos + strlen($marca);
            $fin = strpos($pdf, 'endstream', $inicio);
            $fin = $fin === false ? strlen($pdf) : $fin;

            $filtros = $this->filtros($this->diccionario($pdf, $pos));
            if ($filtros !== [] && in_array($filtros[0], ['FlateDecode', 'Fl'], true)) {
                $restan = min(self::MAX_BYTES_FLUJO, self::MAX_BYTES_DECODIFICADOS - $total);
                $total += $this->inflarAcotado($pdf, $inicio, $fin, $restan, $total);
            } else {
                $total += $fin - $inicio;
            }
            if ($total > self::MAX_BYTES_DECODIFICADOS) {
                throw $this->error('El PDF decodificado supera el total máximo de '.self::MAX_BYTES_DECODIFICADOS.' bytes.');
            }
        }
    }

    /** Texto del diccionario del flujo: desde el último "obj" antes de `>>` (como mucho 4 KB atrás). */
    private function diccionario(string $pdf, int $pos): string
    {
        $desde = max(0, $pos - 4096);
        $tramo = substr($pdf, $desde, $pos - $desde + 2);
        $obj = strrpos($tramo, 'obj');

        return $obj === false ? $tramo : substr($tramo, $obj);
    }

    /**
     * @return list<string> filtros en el orden en que se aplican al decodificar
     *
     * @throws ErrorFuente formato, si un filtro puede expandir sin límite verificable
     */
    private function filtros(string $dic): array
    {
        if (! preg_match('/\/Filter\s*(\/[A-Za-z0-9]+|\[[^\]]*\]|[^\/\[\s>][^\/>]*)/', $dic, $f)) {
            return [];
        }
        if (! str_starts_with($f[1], '/') && ! str_starts_with($f[1], '[')) {
            throw $this->error('Flujo con filtro por referencia: no se puede verificar su tamaño.');
        }
        preg_match_all('/\/([A-Za-z0-9]+)/', $f[1], $n);
        $filtros = $n[1];

        foreach ($filtros as $i => $filtro) {
            $esFlate = in_array($filtro, ['FlateDecode', 'Fl'], true);
            if (($esFlate && $i > 0) || (! $esFlate && ! in_array($filtro, self::FILTROS_SIN_EXPANSION, true))) {
                throw $this->error("Flujo con filtro {$f[1]}: no se puede verificar su tamaño.");
            }
        }

        return $filtros;
    }

    /**
     * Infla por trozos sin guardar la salida. Si los datos están dañados, cuenta lo inflado hasta
     * el error (lo mismo que obtendría pdfparser).
     *
     * @return int bytes decodificados
     *
     * @throws ErrorFuente formato, si pasa de $tope
     */
    private function inflarAcotado(string $pdf, int $inicio, int $fin, int $tope, int $previo): int
    {
        $z = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($z === false) {
            throw $this->error('No se pudo iniciar zlib.');
        }
        $salida = 0;
        for ($p = $inicio; $p < $fin; $p += self::TROZO) {
            $trozo = substr($pdf, $p, min(self::TROZO, $fin - $p));
            $out = @inflate_add($z, $trozo, ZLIB_SYNC_FLUSH);
            if ($out === false) {
                return $salida;
            }
            $salida += strlen($out);
            if ($salida > $tope) {
                throw $this->error($previo + $salida > self::MAX_BYTES_DECODIFICADOS
                    ? 'El PDF decodificado supera el total máximo de '.self::MAX_BYTES_DECODIFICADOS.' bytes.'
                    : 'Un flujo del PDF supera el máximo de '.self::MAX_BYTES_FLUJO.' bytes decodificados.');
            }
            if (inflate_get_status($z) === ZLIB_STREAM_END) {
                break;
            }
        }

        return $salida;
    }

    private function error(string $mensaje): ErrorFuente
    {
        return new ErrorFuente(ErrorFuente::FORMATO, $mensaje, 'portal');
    }
}
