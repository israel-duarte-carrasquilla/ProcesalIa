<?php

namespace App\Fuentes\Cpnu;

final class DetalleCpnu
{
    public function __construct(
        public readonly int $idProceso,
        public readonly string $llaveProceso,
        public readonly ?string $codDespachoCompleto,
        public readonly ?string $despacho,
        public readonly ?string $ponente,
        public readonly ?string $tipoProceso,
        public readonly ?string $claseProceso,
        public readonly ?string $subclaseProceso,
        public readonly ?string $recurso,
        public readonly ?string $ubicacion,
        public readonly ?string $fechaProceso,
        public readonly ?string $ultimaActualizacion,
    ) {}

    public static function desdeArray(array $d): self
    {
        return new self(
            (int) $d['idRegProceso'],
            (string) Normaliza::texto($d['llaveProceso'] ?? ''),
            Normaliza::texto($d['codDespachoCompleto'] ?? null),
            Normaliza::texto($d['despacho'] ?? null),
            Normaliza::texto($d['ponente'] ?? null),
            Normaliza::texto($d['tipoProceso'] ?? null),
            Normaliza::texto($d['claseProceso'] ?? null),
            Normaliza::texto($d['subclaseProceso'] ?? null),
            Normaliza::texto($d['recurso'] ?? null),
            Normaliza::texto($d['ubicacion'] ?? null),
            Normaliza::fecha($d['fechaProceso'] ?? null),
            Normaliza::fecha($d['ultimaActualizacion'] ?? null),
        );
    }
}
