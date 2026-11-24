<?php

namespace App\Dominio;

/**
 * Número de radicado colombiano: 23 dígitos (21 de base + 2 de terminación).
 */
final class Radicado
{
    private function __construct(private readonly string $digitos)
    {
    }

    public static function desdeTexto(string $texto): self
    {
        $limpio = preg_replace('/[\s\-.\'"`]+/u', '', $texto) ?? '';

        if ($limpio !== '' && preg_match('/\D/', $limpio) === 1) {
            throw new RadicadoInvalido('El radicado contiene caracteres no numéricos.');
        }

        $n = strlen($limpio);
        if ($n !== 23) {
            throw new RadicadoInvalido("El radicado debe tener 23 dígitos y tiene {$n}.");
        }

        return new self($limpio);
    }

    public function completo(): string
    {
        return $this->digitos;
    }

    public function base(): string
    {
        return substr($this->digitos, 0, 21);
    }

    public function terminacion(): string
    {
        return substr($this->digitos, 21, 2);
    }

    public function codigoDespacho(): string
    {
        return substr($this->digitos, 0, 12);
    }

    public function anio(): string
    {
        return substr($this->digitos, 12, 4);
    }

    /** Forma "AAAA-NNNNN-TT" para buscar en PDF. */
    public function formaCorta(): string
    {
        return $this->anio().'-'.substr($this->digitos, 16, 5).'-'.$this->terminacion();
    }

    /**
     * Si el candidato (23 dígitos) es un radicado de otro cuyo cero inicial se perdió
     * y se corrió un dígito, devuelve ese radicado conocido; si no, null.
     *
     * @param  list<string>  $otrosCompletos
     */
    public static function esProbableErrorDeCopia(string $candidato, array $otrosCompletos): ?string
    {
        if (preg_match('/^\d{23}$/', $candidato) !== 1) {
            return null;
        }

        $esperado = '0'.substr($candidato, 0, 22);

        return in_array($esperado, $otrosCompletos, true) ? $esperado : null;
    }
}
