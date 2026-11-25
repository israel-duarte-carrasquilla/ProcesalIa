<?php

namespace App\Fuentes\Cpnu;

final class ActuacionCpnu
{
    public function __construct(
        public readonly int $idRegActuacion,
        public readonly ?int $consActuacion,
        public readonly ?string $fechaActuacion,
        public readonly string $actuacion,
        public readonly ?string $anotacion,
        public readonly ?string $fechaInicial,
        public readonly ?string $fechaFinal,
        public readonly ?string $fechaRegistro,
        public readonly ?string $codRegla,
        public readonly bool $conDocumentos,
    ) {}

    public static function desdeArray(array $a): self
    {
        return new self(
            (int) $a['idRegActuacion'],
            isset($a['consActuacion']) ? (int) $a['consActuacion'] : null,
            Normaliza::fecha($a['fechaActuacion'] ?? null),
            (string) Normaliza::texto($a['actuacion'] ?? ''),
            Normaliza::texto($a['anotacion'] ?? null),
            Normaliza::fecha($a['fechaInicial'] ?? null),
            Normaliza::fecha($a['fechaFinal'] ?? null),
            Normaliza::fecha($a['fechaRegistro'] ?? null),
            Normaliza::texto($a['codRegla'] ?? null),
            (bool) ($a['conDocumentos'] ?? false),
        );
    }
}
