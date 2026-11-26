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
 */
class TextoPdf
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Tope de memoria para descomprimir cada flujo del PDF (evita bombas de compresión). */
    private const MAX_BYTES_FLUJO = 64 * 1024 * 1024;

    public function __construct(private readonly int $maxBytes = self::MAX_BYTES) {}

    /**
     * Un PDF sin texto (escaneado) devuelve ''.
     *
     * @throws ErrorFuente formato, si el PDF supera el tamaño máximo, está vacío o no se puede leer
     */
    public function extraer(string $bytesPdf): string
    {
        $tam = strlen($bytesPdf);
        if ($tam > $this->maxBytes) {
            throw new ErrorFuente(ErrorFuente::FORMATO, "PDF de {$tam} bytes: supera el tamaño máximo de {$this->maxBytes}.", 'portal');
        }
        if (! str_starts_with(ltrim(substr($bytesPdf, 0, 1024)), '%PDF-')) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'La respuesta no es un PDF.', 'portal');
        }

        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::MAX_BYTES_FLUJO);

        try {
            return (new Parser([], $config))->parseContent($bytesPdf)->getText();
        } catch (Throwable $e) {
            // pdfparser lanza Exception, TypeError o Error según cómo esté dañado el archivo.
            throw new ErrorFuente(ErrorFuente::FORMATO, 'PDF ilegible: '.$e->getMessage(), 'portal', $e);
        }
    }
}
