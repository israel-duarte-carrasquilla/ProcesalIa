<?php

namespace App\Fuentes\Cpnu;

final readonly class DocumentoCpnu
{
    public function __construct(
        public int $idRegDocumento,
        public string $nombre,
        public ?string $descripcion,
        public ?string $tipo,
        public ?string $fechaCarga,
    ) {}

    public static function desdeArray(array $d): self
    {
        return new self(
            (int) $d['idRegDocumento'],
            (string) Normaliza::texto($d['nombre'] ?? ''),
            Normaliza::texto($d['descripcion'] ?? null),
            Normaliza::texto($d['tipo'] ?? null),
            Normaliza::fecha($d['fechaCarga'] ?? null),
        );
    }
}
