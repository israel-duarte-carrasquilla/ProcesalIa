<?php

namespace App\Http\Requests\Plataforma;

use App\Enums\Rol;
use App\Http\Requests\Concerns\ValidaIdentificacion;
use Illuminate\Foundation\Http\FormRequest;

class ActualizarOrganizacionRequest extends FormRequest
{
    use ValidaIdentificacion;

    public function authorize(): bool
    {
        return $this->user()?->rol === Rol::Superadmin;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:255'],
            'facturacion_nombre' => ['required', 'string', 'max:255'],
            ...$this->reglasIdentificacion(obligatorio: true),
            'facturacion_direccion' => ['nullable', 'string', 'max:255'],
            'facturacion_ciudad' => ['nullable', 'string', 'max:100'],
            'facturacion_telefono' => ['nullable', 'string', 'max:30'],
            'contacto_facturacion_nombre' => ['nullable', 'string', 'max:255'],
            'contacto_facturacion_telefono' => ['nullable', 'string', 'max:30'],
            'contacto_facturacion_correo' => ['nullable', 'string', 'email', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'nombre' => 'el nombre de la organización',
            'facturacion_nombre' => 'el nombre o razón social de facturación',
            ...$this->atributosIdentificacion(),
            'facturacion_direccion' => 'la dirección',
            'facturacion_ciudad' => 'la ciudad',
            'facturacion_telefono' => 'el teléfono',
            'contacto_facturacion_nombre' => 'el nombre de quien recibe las facturas',
            'contacto_facturacion_telefono' => 'el teléfono de quien recibe las facturas',
            'contacto_facturacion_correo' => 'el correo de quien recibe las facturas',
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
