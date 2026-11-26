<?php

namespace App\Http\Requests\Concerns;

use App\Dominio\Identificacion\NumeroIdentificacion;
use App\Enums\TipoIdentificacion;
use App\Rules\NumeroIdentificacionValido;
use Illuminate\Validation\Rule;

/** Reglas comunes de los datos mínimos de facturación (tipo, número y correo). */
trait ValidaIdentificacion
{
    /** @return array<string, list<mixed>> */
    protected function reglasIdentificacion(bool $obligatorio): array
    {
        return [
            'tipo_identificacion' => [$obligatorio ? 'required' : 'required_with:numero_identificacion', 'nullable', Rule::enum(TipoIdentificacion::class)],
            'numero_identificacion' => [$obligatorio ? 'required' : 'required_with:tipo_identificacion', 'nullable', 'string', 'max:30',
                new NumeroIdentificacionValido($this->input('tipo_identificacion'))],
            'correo_facturacion' => [$obligatorio ? 'required' : 'nullable', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos  datos ya validados
     * @return array<string, mixed>
     */
    protected function normalizarIdentificacion(array $datos): array
    {
        if (isset($datos['tipo_identificacion'], $datos['numero_identificacion'])) {
            $datos['numero_identificacion'] = NumeroIdentificacion::normalizar(
                TipoIdentificacion::from($datos['tipo_identificacion']), $datos['numero_identificacion'],
            );
        }

        return $datos;
    }
}
