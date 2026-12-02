<?php

namespace App\Fuentes\Cpnu;

final class ResultadoActuaciones
{
    /**
     * @param  list<ActuacionCpnu>  $actuaciones  nuevas, en orden cronológico ascendente
     * @param  bool  $encontroConocido  true si era la primera carga (sin id conocido) o se vio el id conocido
     * @param  list<ActuacionCpnu>  $restoPagina  las que venían debajo del id conocido en su misma página
     *                                           (orden ascendente). CPNU ordena por fecha de la actuación: una
     *                                           registrada tarde con fecha vieja queda debajo de la última conocida.
     */
    public function __construct(
        public readonly array $actuaciones,
        public readonly bool $encontroConocido,
        public readonly array $restoPagina = [],
    ) {}
}
