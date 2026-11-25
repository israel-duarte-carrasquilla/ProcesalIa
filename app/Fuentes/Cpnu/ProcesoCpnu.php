<?php

namespace App\Fuentes\Cpnu;

final class ProcesoCpnu
{
    public function __construct(
        public readonly int $idProceso,
        public readonly ?int $idConexion,
        public readonly string $llaveProceso,
        public readonly ?string $fechaProceso,
        public readonly ?string $fechaUltimaActuacion,
        public readonly string $despacho,
        public readonly ?string $departamento,
        public readonly ?string $sujetosProcesales,
        public readonly bool $esPrivado,
    ) {}

    public static function desdeArray(array $p): self
    {
        $sujetos = Normaliza::texto($p['sujetosProcesales'] ?? null);
        $despacho = (string) Normaliza::texto($p['despacho'] ?? '');
        $privado = (bool) ($p['esPrivado'] ?? false)
            || stripos((string) $sujetos, 'PROCESO PRIVADO') !== false
            || stripos($despacho, 'PROCESO PRIVADO') !== false;

        return new self(
            (int) $p['idProceso'],
            isset($p['idConexion']) ? (int) $p['idConexion'] : null,
            (string) Normaliza::texto($p['llaveProceso'] ?? ''),
            Normaliza::fecha($p['fechaProceso'] ?? null),
            Normaliza::fecha($p['fechaUltimaActuacion'] ?? null),
            $despacho,
            Normaliza::texto($p['departamento'] ?? null),
            $sujetos,
            $privado,
        );
    }
}
