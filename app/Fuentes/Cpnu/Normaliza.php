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

    /** Fecha "2026-05-19T00:00:00" -> "2026-05-19"; null si no hay. */
    public static function fecha(mixed $v): ?string
    {
        $t = self::texto($v);

        return $t === null ? null : substr($t, 0, 10);
    }
}
