<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

/**
 * Fecha de fijación del estado de una actuación (spec 6.5).
 *
 * - ambigua: varias fuentes del mismo paso daban fechas distintas; se tomó la más temprana
 *   y se marca para revisión (nunca se adivina en silencio).
 * - terminoInicial/terminoFinal: fechaInicial/fechaFinal de CPNU solo cuando son un término
 *   real (p. ej. "Fijación En Lista (5) Dias"); null cuando solo repiten la fijación
 *   (p. ej. "Auto Fija Fecha") o no se puede saber.
 */
final readonly class ResultadoFijacion
{
    public const ORIGEN_CPNU = 'cpnu_fijacion';

    public const ORIGEN_PORTAL = 'portal_estado';

    public const ORIGEN_POR_CONFIRMAR = 'por_confirmar';

    /**
     * Fecha del estado leído de su PDF (Plan 2c), para la actuación con vínculo alta a él. Es
     * cierta y prevalece sobre las demás; la aplica RecalculadorFijacion, no esta regla pura.
     */
    public const ORIGEN_ESTADO_PDF = 'estado_pdf';

    /** Para las propias actuaciones "Fijacion Estado". */
    public const ORIGEN_PROPIA = 'propia';

    public function __construct(
        public ?string $fecha,
        public string $origen,
        public ?string $numeroEstado = null,
        public bool $ambigua = false,
        public ?string $terminoInicial = null,
        public ?string $terminoFinal = null,
    ) {}
}
