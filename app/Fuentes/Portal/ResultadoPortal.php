<?php

namespace App\Fuentes\Portal;

use DateTimeImmutable;

/** Un resultado de búsqueda del portal de Publicaciones Procesales. */
final readonly class ResultadoPortal
{
    public function __construct(
        public int $fileEntryId,
        public string $titulo,
        /** Momento de subida al portal, en UTC. */
        public ?DateTimeImmutable $subidaAt,
        public ?string $subidaPor,
        public ?string $extracto,
        public string $urlVista,
    ) {}
}
