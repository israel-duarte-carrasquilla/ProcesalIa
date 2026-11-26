<?php

declare(strict_types=1);

namespace App\Dominio\Estados;

/**
 * Una fila de la tabla de un estado: el radicado completo, la fecha del auto y la anotación.
 * No guarda clase ni partes (datos personales de casos ajenos).
 */
final readonly class FilaEstado
{
    public function __construct(
        /** Radicado completo, exactamente 23 dígitos. */
        public string $radicado23,
        /** Fecha del auto 'Y-m-d', o null si la fila no traía una fecha reconocible. */
        public ?string $fechaAuto,
        /** Anotación con sus líneas unidas por un espacio ('' si no se leyó). */
        public string $anotacion,
    ) {}
}
