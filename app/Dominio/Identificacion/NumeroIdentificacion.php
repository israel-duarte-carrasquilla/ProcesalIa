<?php

namespace App\Dominio\Identificacion;

use App\Enums\TipoIdentificacion;

/**
 * Valida y normaliza un número de identificación según su tipo (sin I/O).
 *
 * En todos los tipos se eliminan los espacios (incluido el espacio duro) y se rechazan
 * los números formados solo por ceros. Los puntos solo valen como separadores de miles.
 *
 * - NIT: siempre con dígito de verificación (algoritmo de la DIAN). Base de 8 a 10 dígitos.
 *   Con guion ("900.123.456-8") se comprueba el DV; sin guion (9 a 11 dígitos) el último
 *   dígito se toma como DV si cuadra. Se guarda como "base-DV".
 * - CC: 5 a 10 dígitos; se guarda solo con dígitos.
 * - CE: 3 a 15 letras o números, en mayúsculas.
 * - PA y NIT de otro país: 3 a 20 letras, números o guiones, en mayúsculas.
 */
final class NumeroIdentificacion
{
    /** Pesos de la DIAN, aplicados de derecha a izquierda. */
    private const PESOS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

    /** Dígitos, con puntos opcionales solo como separadores de miles. */
    private const DIGITOS_CON_MILES = '(?:\d+|\d{1,3}(?:\.\d{3})+)';

    public const MENSAJE_NIT_SIN_DV = 'Escribe el NIT con su dígito de verificación, por ejemplo 900123456-8.';

    public static function normalizar(TipoIdentificacion $tipo, string $numero): string
    {
        $numero = preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', '', $numero) ?? '';

        $normalizado = match ($tipo) {
            TipoIdentificacion::NIT => self::nit($numero),
            TipoIdentificacion::CC => self::cedula($numero),
            TipoIdentificacion::CE => self::patron($numero, '/^[A-Za-z0-9]{3,15}$/',
                'La cédula de extranjería debe tener entre 3 y 15 letras o números.'),
            TipoIdentificacion::PA, TipoIdentificacion::NIT_EXT => self::patron($numero, '/^[A-Za-z0-9-]{3,20}$/',
                'El número debe tener entre 3 y 20 letras, números o guiones.'),
        };

        if (preg_match('/^[0-]+$/', $normalizado) === 1) {
            throw new IdentificacionInvalida('El número de identificación no puede ser solo ceros.');
        }

        return $normalizado;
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
        $formato = 'El NIT debe tener de 8 a 10 dígitos más el dígito de verificación (p. ej. 900.123.456-8).';

        if (preg_match('/^('.self::DIGITOS_CON_MILES.')(?:-(\d))?$/', $numero, $m) !== 1) {
            throw new IdentificacionInvalida($formato);
        }
        $digitos = str_replace('.', '', $m[1]);

        if (isset($m[2])) {
            [$base, $dv] = [$digitos, (int) $m[2]];
            if (preg_match('/^\d{8,10}$/', $base) !== 1) {
                throw new IdentificacionInvalida($formato);
            }
            $esperado = self::digitoVerificacion($base);
            if ($dv !== $esperado) {
                throw new IdentificacionInvalida("El dígito de verificación del NIT no es correcto (debería ser {$esperado}).");
            }

            return $base.'-'.$dv;
        }

        // Sin guion: el último dígito es el DV solo si cuadra con los anteriores.
        if (preg_match('/^\d{9,11}$/', $digitos) !== 1) {
            throw new IdentificacionInvalida($formato);
        }
        $base = substr($digitos, 0, -1);
        if ((int) substr($digitos, -1) !== self::digitoVerificacion($base)) {
            throw new IdentificacionInvalida(self::MENSAJE_NIT_SIN_DV);
        }

        return $base.'-'.substr($digitos, -1);
    }

    private static function cedula(string $numero): string
    {
        if (preg_match('/^'.self::DIGITOS_CON_MILES.'$/', $numero) !== 1
            || preg_match('/^\d{5,10}$/', $digitos = str_replace('.', '', $numero)) !== 1) {
            throw new IdentificacionInvalida('La cédula de ciudadanía debe tener entre 5 y 10 dígitos.');
        }

        return $digitos;
    }

    private static function patron(string $numero, string $regex, string $mensaje): string
    {
        if (preg_match($regex, $numero) !== 1) {
            throw new IdentificacionInvalida($mensaje);
        }

        return strtoupper($numero);
    }
}
