<?php

namespace App\Rules;

use App\Dominio\Identificacion\IdentificacionInvalida;
use App\Dominio\Identificacion\NumeroIdentificacion;
use App\Enums\TipoIdentificacion;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Valida el número según el tipo de identificación; si el tipo no es válido, lo reporta su propia regla. */
class NumeroIdentificacionValido implements ValidationRule
{
    public function __construct(private readonly mixed $tipo)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $tipo = is_string($this->tipo) ? TipoIdentificacion::tryFrom($this->tipo) : null;
        if ($tipo === null || ! is_string($value)) {
            return;
        }

        try {
            NumeroIdentificacion::normalizar($tipo, $value);
        } catch (IdentificacionInvalida $e) {
            $fail($e->getMessage());
        }
    }
}
