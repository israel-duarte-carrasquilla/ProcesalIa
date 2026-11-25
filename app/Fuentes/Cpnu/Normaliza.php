<?php

namespace App\Fuentes\Cpnu;

/** Normalización de los valores crudos de CPNU. */
final class Normaliza
{
    public static function texto(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');

        return $t === '' ? null : $t;
    }

    /** Fecha "2026-05-19T00:00:00" -> "2026-05-19"; null si no hay; ErrorFuente(formato) si no es una fecha. */
    public static function fecha(mixed $v): ?string
    {
        $t = self::texto($v);

        if ($t === null) {
            return null;
        }
        $f = substr($t, 0, 10);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $f);
        if ($dt === false || $dt->format('Y-m-d') !== $f) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'Fecha inválida en la respuesta de CPNU: '.$t);
        }

        return $f;
    }
}
