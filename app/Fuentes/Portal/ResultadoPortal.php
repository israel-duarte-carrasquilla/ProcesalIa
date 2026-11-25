<?php

namespace App\Fuentes\Portal;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Un resultado de búsqueda del portal de Publicaciones Procesales: un documento (PDF, con
 * fileEntryId) o un "Artículo de contenido web" (assetEntryId con type=content, sin PDF).
 * Exactamente una de las dos identidades.
 */
final readonly class ResultadoPortal
{
    public function __construct(
        public ?int $fileEntryId,
        public string $titulo,
        /** Momento de subida al portal, en UTC. */
        public ?DateTimeImmutable $subidaAt,
        public ?string $subidaPor,
        public ?string $extracto,
        public string $urlVista,
        public ?int $assetEntryId = null,
        public bool $esContenidoWeb = false,
    ) {
        $valido = $esContenidoWeb
            ? $assetEntryId !== null && $fileEntryId === null
            : $fileEntryId !== null && $assetEntryId === null;
        if (! $valido) {
            throw new InvalidArgumentException('Un resultado del portal tiene exactamente una identidad: fileEntryId, o assetEntryId de contenido web.');
        }
    }

    /** Identidad única entre documentos y contenidos web: "f:{fileEntryId}" o "a:{assetEntryId}". */
    public function clave(): string
    {
        return $this->esContenidoWeb ? "a:{$this->assetEntryId}" : "f:{$this->fileEntryId}";
    }

    /** Columna de publicaciones que guarda la identidad y su valor. @return array{0: string, 1: int} */
    public function columnaIdentidad(): array
    {
        return $this->esContenidoWeb
            ? ['portal_asset_entry_id', (int) $this->assetEntryId]
            : ['portal_file_entry_id', (int) $this->fileEntryId];
    }
}
