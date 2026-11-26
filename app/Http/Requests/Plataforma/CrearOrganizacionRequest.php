<?php

namespace App\Http\Requests\Plataforma;

use App\Acciones\InvitarUsuario;
use App\Enums\Rol;
use App\Http\Requests\Concerns\ValidaIdentificacion;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class CrearOrganizacionRequest extends FormRequest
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
            'organizacion' => ['required', 'string', 'max:255'],
            ...$this->reglasIdentificacion(obligatorio: false),
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => InvitarUsuario::MENSAJE_CORREO_TOMADO];
    }

    public function attributes(): array
    {
        return [
            'tipo_identificacion' => 'tipo de identificación',
            'numero_identificacion' => 'número de identificación',
            'correo_facturacion' => 'correo de facturación',
        ];
    }

    /** Datos validados con el número de identificación normalizado. */
    public function datos(): array
    {
        return $this->normalizarIdentificacion($this->validated());
    }
}
