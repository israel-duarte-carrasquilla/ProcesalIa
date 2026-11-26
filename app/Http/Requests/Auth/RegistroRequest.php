<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Concerns\ValidaIdentificacion;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules;

/** Registro público: datos de la cuenta y, opcionales, los datos mínimos de facturación. */
class RegistroRequest extends FormRequest
{
    use ValidaIdentificacion;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'organizacion' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'acepta_terminos' => ['accepted'],
            'facturacion_nombre' => ['nullable', 'string', 'max:255'],
            ...$this->reglasIdentificacion(obligatorio: false),
        ];
    }

    public function messages(): array
    {
        return [
            'acepta_terminos.accepted' => 'Debes aceptar los términos y condiciones.',
            'email.unique' => 'Ya existe una cuenta con ese correo.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
        ] + $this->mensajesEnEspanol();
    }

    public function attributes(): array
    {
        return [
            'organizacion' => 'el nombre de la empresa',
            'name' => 'tu nombre',
            'email' => 'el correo',
            'password' => 'la contraseña',
            'facturacion_nombre' => 'el nombre o razón social de facturación',
            ...$this->atributosIdentificacion(),
        ];
    }

    /** Datos de facturación validados y normalizados; solo los que se diligenciaron. */
    public function facturacion(): array
    {
        $datos = $this->normalizarIdentificacion($this->safe()->only([
            'facturacion_nombre', 'tipo_identificacion', 'numero_identificacion', 'correo_facturacion',
        ]));

        return array_filter($datos, fn ($v) => filled($v));
    }
}
