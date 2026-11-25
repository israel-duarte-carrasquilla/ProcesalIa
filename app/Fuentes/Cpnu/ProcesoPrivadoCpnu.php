<?php

namespace App\Fuentes\Cpnu;

/**
 * CPNU responde 404 {"Message":"No se puede ver el detalle de un proceso privado"} al pedir el
 * detalle (u otra parte) de un proceso privado. No es una caída de la fuente.
 */
class ProcesoPrivadoCpnu extends ErrorFuente
{
    public function __construct(string $mensaje)
    {
        parent::__construct(self::HTTP, $mensaje, 'cpnu', httpStatus: 404);
    }
}
