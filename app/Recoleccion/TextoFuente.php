<?php

namespace App\Recoleccion;

use Illuminate\Support\Str;

/** Ayudas de texto para guardar datos de las fuentes. */
final class TextoFuente
{
    /** Recorta un texto de la fuente al largo de su columna. */
    public static function corto(?string $valor, int $largo = 255): ?string
    {
        return $valor === null ? null : Str::limit($valor, $largo, '');
    }

    /** Sin tildes, espacios colapsados, mayúsculas (spec 6.3). */
    public static function nombreNormalizado(string $nombre): string
    {
        $t = Str::upper(Str::ascii($nombre));
        $t = trim((string) preg_replace('/\s+/', ' ', $t));

        return Str::limit($t, 191, '');
    }

    /** Minúsculas, sin tildes, sin extensión, espacios y guiones bajos colapsados. */
    public static function nombreArchivo(string $nombre): string
    {
        $t = Str::lower(Str::ascii(trim($nombre)));
        $t = (string) preg_replace('/\.[a-z0-9]{1,5}$/', '', $t);
        $t = (string) preg_replace('/[\s_]+/', ' ', $t);

        return trim($t);
    }
}
