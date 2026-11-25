<?php

namespace App\Fuentes\Cpnu;

final class SujetoCpnu
{
    public function __construct(
        public readonly int $idRegSujeto,
        public readonly string $tipoSujeto,
        public readonly bool $esEmplazado,
        public readonly ?string $identificacion,
        public readonly string $nombreRazonSocial,
    ) {}

    public static function desdeArray(array $s): self
    {
        return new self(
            (int) $s['idRegSujeto'],
            (string) Normaliza::texto($s['tipoSujeto'] ?? ''),
            (bool) ($s['esEmplazado'] ?? false),
            Normaliza::texto($s['identificacion'] ?? null),
            (string) Normaliza::texto($s['nombreRazonSocial'] ?? ''),
        );
    }
}
