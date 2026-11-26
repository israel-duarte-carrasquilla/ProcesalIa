<?php

namespace App\Dominio\Identificacion;

use App\Enums\TipoIdentificacion;

/**
 * Valida y normaliza un número de identificación según su tipo (sin I/O).
 *
 * - NIT: 9 o 10 dígitos, puntos opcionales y "-DV" opcional; se guarda como dígitos
 *   y, si viene DV, "-DV". El DV se comprueba con el algoritmo de la DIAN.
 * - CC: 5 a 10 dígitos, puntos opcionales; se guarda solo con dígitos.
 * - CE: 3 a 15 caracteres alfanuméricos.
 * - PA y NIT de otro país: 3 a 20 caracteres alfanuméricos o guiones.
 */
final class NumeroIdentificacion
{
    /** Pesos de la DIAN, aplicados de derecha a izquierda. */
    private const PESOS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

    public static function normalizar(TipoIdentificacion $tipo, string $numero): string
    {
        $numero = trim($numero);

        return match ($tipo) {
            TipoIdentificacion::NIT => self::nit($numero),
            TipoIdentificacion::CC => self::cedula($numero),
            TipoIdentificacion::CE => self::patron($numero, '/^[A-Za-z0-9]{3,15}$/',
                'La cédula de extranjería debe tener entre 3 y 15 letras o números.'),
            TipoIdentificacion::PA, TipoIdentificacion::NIT_EXT => self::patron($numero, '/^[A-Za-z0-9-]{3,20}$/',
                'El número debe tener entre 3 y 20 letras, números o guiones.'),
        };
    }

    /** Dígito de verificación de un NIT colombiano (solo dígitos, sin DV). */
    public static function digitoVerificacion(string $digitos): int
    {
        if (preg_match('/^\d{1,15}$/', $digitos) !== 1) {
            throw new IdentificacionInvalida('El NIT debe contener solo dígitos.');
        }

        $suma = 0;
        foreach (array_reverse(str_split($digitos)) as $i => $d) {
            $suma += (int) $d * self::PESOS[$i];
        }
        $residuo = $suma % 11;

        return $residuo > 1 ? 11 - $residuo : $residuo;
    }

    private static function nit(string $numero): string
    {
        if (preg_match('/^([\d.]+)(?:-(\d))?$/', $numero, $m) !== 1
            || preg_match('/^\d{9,10}$/', $digitos = str_replace('.', '', $m[1])) !== 1) {
            throw new IdentificacionInvalida('El NIT debe tener 9 o 10 dígitos, con dígito de verificación opcional (p. ej. 900.123.456-8).');
        }

        if (! isset($m[2])) {
            return $digitos;
        }

        $esperado = self::digitoVerificacion($digitos);
        if ((int) $m[2] !== $esperado) {
            throw new IdentificacionInvalida("El dígito de verificación del NIT no es correcto (debería ser {$esperado}).");
        }

        return $digitos.'-'.$m[2];
    }

    private static function cedula(string $numero): string
    {
        $digitos = str_replace('.', '', $numero);
        if (preg_match('/^[\d.]+$/', $numero) !== 1 || preg_match('/^\d{5,10}$/', $digitos) !== 1) {
            throw new IdentificacionInvalida('La cédula de ciudadanía debe tener entre 5 y 10 dígitos.');
        }

        return $digitos;
    }

    private static function patron(string $numero, string $regex, string $mensaje): string
    {
        if (preg_match($regex, $numero) !== 1) {
            throw new IdentificacionInvalida($mensaje);
        }

        return $numero;
    }
}
