<?php

namespace App\Http\Requests\Cuenta;

use App\Acciones\ActivarOrganizacionRegistrada;
use App\Http\Requests\Concerns\ValidaIdentificacion;
use Illuminate\Foundation\Http\FormRequest;

/** El administrador de una organización registrada y pendiente completa la facturación mínima. */
class CompletarFacturacionRequest extends FormRequest
{
    use ValidaIdentificacion;

    public function authorize(): bool
    {
        return ActivarOrganizacionRegistrada::puedeCompletarFacturacion($this->user());
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'facturacion_nombre' => ['required', 'string', 'max:255'],
            ...$this->reglasIdentificacion(obligatorio: true),
        ];
    }

    public function attributes(): array
    {
        return [
            'facturacion_nombre' => 'el nombre o razón social de facturación',
            ...$this->atributosIdentificacion(),
        ];
    }

    public function messages(): array
    {
        return $this->mensajesEnEspanol();
    }

    /** Datos validados con el número de identificación normalizado. */
    public function datos(): array
    {
        return $this->normalizarIdentificacion($this->validated());
    }
}
