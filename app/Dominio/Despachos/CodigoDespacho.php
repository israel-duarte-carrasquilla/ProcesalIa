<?php

declare(strict_types=1);

namespace App\Dominio\Despachos;

use InvalidArgumentException;

/**
 * Código de despacho judicial de 12 dígitos: departamento(2) + municipio(3) + entidad(2) +
 * especialidad(2) + número(3). Ej.: 080013110009 = 08 Atlántico, 001 Barranquilla,
 * 31 juzgado de circuito, 10 familia, despacho 009. Sin I/O.
 */
final class CodigoDespacho
{
    public const LARGO = 12;

    /**
     * Código limpio (sin espacios al borde) o null si no es válido. Con $rellenar, un código de
     * 11 dígitos recupera el cero inicial que Excel quita al guardarlo como número.
     */
    public static function normalizar(?string $codigo, bool $rellenar = false): ?string
    {
        $c = trim((string) $codigo, " \t\n\r\0\x0B\u{A0}");
        if ($rellenar && preg_match('/^\d{11}$/', $c) === 1) {
            $c = '0'.$c;
        }

        return self::valido($c) ? $c : null;
    }

    public static function valido(?string $codigo): bool
    {
        return preg_match('/^\d{12}$/', (string) $codigo) === 1;
    }

    /**
     * @return array{departamento: string, municipio: string, entidad: string, especialidad: string, numero: string}
     *
     * @throws InvalidArgumentException si no son 12 dígitos
     */
    public static function partes(string $codigo): array
    {
        $c = self::normalizar($codigo) ?? throw new InvalidArgumentException('El código de despacho debe tener exactamente 12 dígitos.');

        return [
            'departamento' => substr($c, 0, 2),
            'municipio' => substr($c, 2, 3),
            'entidad' => substr($c, 5, 2),
            'especialidad' => substr($c, 7, 2),
            'numero' => substr($c, 9, 3),
        ];
    }
}
