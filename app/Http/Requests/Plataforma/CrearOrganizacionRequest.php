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
        return ['email.unique' => InvitarUsuario::MENSAJE_CORREO_TOMADO] + $this->mensajesEnEspanol();
    }

    public function attributes(): array
    {
        return [
            'organizacion' => 'el nombre de la organización',
            ...$this->atributosIdentificacion(),
            'name' => 'el nombre del administrador',
            'email' => 'el correo del administrador',
        ];
    }

    /** Datos validados con el número de identificación normalizado. */
    public function datos(): array
    {
        return $this->normalizarIdentificacion($this->validated());
    }
}
