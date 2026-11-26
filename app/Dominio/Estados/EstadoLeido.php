<?php

declare(strict_types=1);

namespace App\Dominio\Estados;

/** Estado (rptFijacionEstado de Justicia XXI) leído de su texto. */
final readonly class EstadoLeido
{
    public function __construct(
        /** Juzgado tal como aparece en el encabezado, p. ej. "Juzgado De Circuito - Familia 009 Barranquilla". */
        public string $juzgado,
        /** Número del estado ("203"); '' si el encabezado no lo trae. */
        public string $numero,
        /** Fecha de fijación del estado, 'Y-m-d'. */
        public string $fecha,
        /** @var list<FilaEstado> */
        public array $filas,
        /** "Número de Registros: N", o null si no aparece. */
        public ?int $registrosDeclarados,
        /**
         * true si el número declarado no coincide con las filas leídas, o alguna fila quedó sin
         * fecha de auto. El estado se usa igual, con advertencia.
         */
        public bool $incompleto,
    ) {}
}
