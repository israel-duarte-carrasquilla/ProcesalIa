<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

final readonly class ResultadoCalculo
{
    /**
     * @param  array<int, ResultadoFijacion>  $resultados  por id de actuación
     * @param  list<array{0:int,1:int,2:string}>  $vinculos  [actuacionId, publicacionId, confianza]
     * @param  array<int, ?string>  $fechasPublicaciones  por id de publicación (estado: la de su nombre;
     *                                                     providencia: la del estado de su lote)
     */
    public function __construct(
        public array $resultados,
        public array $vinculos,
        public array $fechasPublicaciones,
    ) {}
}
