<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

/**
 * Actuación de CPNU de una sola instancia, tal como la necesita la regla de fijación.
 * Las fechas son 'Y-m-d' (se acepta también 'Y-m-d\TH:i:s'; solo cuenta el día).
 */
final readonly class ActuacionDatos
{
    public function __construct(
        public int $id,
        public string $nombre,
        public ?string $fechaActuacion,
        public ?string $fechaRegistro,
        public ?string $fechaInicial,
        public ?string $fechaFinal,
        public bool $conDocumentos,
        /** Ya tiene documento descargado de CPNU (vínculo seguro con su PDF). */
        public bool $tieneDocumentoCpnu,
    ) {}
}
