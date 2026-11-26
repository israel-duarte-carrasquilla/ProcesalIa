<?php

declare(strict_types=1);

namespace App\Dominio\Despachos;

use DateTimeInterface;

/**
 * Prefijo del juzgado en los títulos de los estados del portal. Sin I/O.
 *
 * Título: "<juzgado en minúsculas>_<DD-MM-AAAA> (n).pdf", a veces con una etiqueta al inicio
 * ("estado NNN ", "estadoNNN ", "Estado No./Nro./N°/Nº NNN ", "ESTADOS NNN ", "estado
 * electrónico NNN "), seguida a veces de "De <día>, DD De <mes> De AAAA " (tribunales) o de
 * "- ". El prefijo conserva el espaciado y los guiones del título (la búsqueda exacta del
 * portal los necesita tal cual); solo pasa a minúsculas.
 */
final class PrefijoEstado
{
    /** Etiqueta de estado al inicio del título (en minúsculas). */
    private const ETIQUETA = '/^estados?\s*(?:electr[oó]nicos?\s*)?(?:(?:nro|no|n[°º]|n)\.?\s*)?\d+\s*/u';

    /** "de martes, 16 de junio de 2026 " tras la etiqueta. */
    private const FECHA_LARGA = '/^de\s+\p{L}+,?\s+\d{1,2}\s+de\s+\p{L}+\s+de\s+\d{4}\s*/u';

    /** Primeras palabras de títulos que no son estados aunque terminen en _DD-MM-AAAA. */
    private const NO_ESTADO = '/^(?:traslados?|autos?|sentencias?|fijaci[oó]n|edictos?|avisos?|notificaci[oó]n|oficios?|providencias?|citaci[oó]n|actas?|resoluci[oó]n|comunicados?|memoriales?)\b/u';

    /** ¿El título empieza con una etiqueta de estado ("estado 065", "Estado No. 96", "ESTADOS 12")? */
    public static function empiezaConEtiqueta(string $titulo): bool
    {
        return preg_match(self::ETIQUETA, trim(mb_strtolower($titulo, 'UTF-8'))) === 1;
    }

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
        $prefijo = trim($resto);
        if (preg_match(self::ETIQUETA, $prefijo) === 1) {
            $prefijo = (string) preg_replace(self::ETIQUETA, '', $prefijo);
            $prefijo = (string) preg_replace(self::FECHA_LARGA, '', $prefijo);
            $prefijo = (string) preg_replace('/^[-–]\s*/u', '', $prefijo);
        }
        $prefijo = trim($prefijo);
        if ($prefijo === '' || preg_match(self::NO_ESTADO, $prefijo) === 1) {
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
