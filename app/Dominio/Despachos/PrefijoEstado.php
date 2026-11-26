<?php

declare(strict_types=1);

namespace App\Dominio\Despachos;

use DateTimeInterface;

/**
 * Prefijo del juzgado en los títulos de los estados del portal. Sin I/O.
 *
 * Título: "<juzgado en minúsculas>_<DD-MM-AAAA> (n).pdf", a veces con "estado NNN ",
 * "estadoNNN " o "estado No. NNN " al inicio. El prefijo conserva el espaciado y los guiones
 * del título (la búsqueda exacta del portal los necesita tal cual); solo pasa a minúsculas.
 */
final class PrefijoEstado
{
    /**
     * @return array{prefijo: string, fecha: string}|null fecha en Y-m-d; null si el título no
     *                                                    termina en _DD-MM-AAAA (válida)
     */
    public static function deTitulo(string $titulo): ?array
    {
        $t = trim(mb_strtolower($titulo, 'UTF-8'));
        $t = (string) preg_replace('/\.pdf$/u', '', $t);
        $t = trim((string) preg_replace('/\s*\(\d+\)$/u', '', $t));

        if (preg_match('/^(.*)_(\d{2})-(\d{2})-(\d{4})$/su', $t, $m) !== 1) {
            return null;
        }
        [, $resto, $dia, $mes, $anio] = $m;
        if (! checkdate((int) $mes, (int) $dia, (int) $anio)) {
            return null;
        }
        $prefijo = trim((string) preg_replace('/^estado\s*(?:no\.?\s*)?\d+\s*/u', '', trim($resto)));
        if ($prefijo === '') {
            return null;
        }

        return ['prefijo' => $prefijo, 'fecha' => "{$anio}-{$mes}-{$dia}"];
    }

    /** Frase exacta para el buscador del portal: "<prefijo>_<DD-MM-AAAA>", con las comillas. */
    public static function consulta(string $prefijo, DateTimeInterface $fecha): string
    {
        return '"'.$prefijo.'_'.$fecha->format('d-m-Y').'"';
    }
}
