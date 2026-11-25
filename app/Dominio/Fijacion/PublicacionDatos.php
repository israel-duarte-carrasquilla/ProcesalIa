<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

/**
 * Publicación del portal de una sola instancia.
 * - tipo: 'estado' | 'providencia' | 'otro'.
 * - subidaAt: clave del lote, solo se compara por igualdad. El reconciliador la arma como
 *   'Y-m-d H:i' en America/Bogota + '|' + autor normalizado (ver ReconciliadorCaso::lote);
 *   null = sin lote.
 * - fechaFijacionEstado / numeroEstado: solo para estados, tomados del nombre del archivo;
 *   la fecha es un día calendario de Bogotá 'Y-m-d' (nunca una fecha-hora UTC).
 */
final readonly class PublicacionDatos
{
    public const ESTADO = 'estado';

    public const PROVIDENCIA = 'providencia';

    public const OTRO = 'otro';

    public function __construct(
        public int $id,
        public string $tipo,
        public string $titulo,
        public ?string $extracto,
        public ?string $subidaAt,
        public ?string $fechaFijacionEstado,
        public ?string $numeroEstado,
    ) {}
}
