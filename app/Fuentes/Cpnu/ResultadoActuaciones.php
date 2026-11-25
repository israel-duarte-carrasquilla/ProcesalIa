<?php

namespace App\Fuentes\Cpnu;

final class ResultadoActuaciones
{
    /**
     * @param  list<ActuacionCpnu>  $actuaciones  nuevas, en orden cronológico ascendente
     * @param  bool  $encontroConocido  true si era la primera carga (sin id conocido) o se vio el id conocido
     */
    public function __construct(
        public readonly array $actuaciones,
        public readonly bool $encontroConocido,
    ) {}
}
