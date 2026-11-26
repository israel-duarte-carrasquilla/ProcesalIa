<?php

declare(strict_types=1);

namespace App\Dominio\Despachos;

use App\Models\CatalogoDespacho;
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
     * ¿Título de estado SIN el nombre del juzgado? ("ESTADO 168 DE NOVIEMBRE 18 DEL 2026 (1).pdf",
     * "Estado N 0116 Julio 23 de 2026.pdf"): empieza con etiqueta de estado, no termina en
     * "_DD-MM-AAAA" y no nombra juzgado, tribunal, corte, sala ni despacho. Un prefijo por nombre
     * nunca encuentra estos estados.
     */
    public static function sinNombreDeJuzgado(string $titulo): bool
    {
        $t = trim(mb_strtolower($titulo, 'UTF-8'));

        return self::empiezaConEtiqueta($t) && self::deTitulo($t) === null
            && preg_match('/\b(?:juzgados?|tribunal(?:es)?|corte|sala|despacho)\b/u', $t) !== 1;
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

    /**
     * Prefijos candidatos de un despacho del catálogo, en el formato de los títulos del portal:
     * "<entidad> - <especialidad> <NNN> <municipio>", en minúsculas y sin tildes (los títulos
     * reales las quitan: "agustin codazzi"). Luego las variantes vistas en títulos reales: sin
     * guion, y con el número tras la primera palabra de la especialidad ("civil 002 mixto"), y con
     * "ñ" si la tiene. Sin municipio, el del final del nombre ("... DE BOGOTÁ"). Sin entidad,
     * especialidad o número (tribunales y cortes, 000): ninguno. Se confirman con la búsqueda
     * exacta antes de guardarse.
     *
     * @return list<string>
     */
    public static function generar(CatalogoDespacho $d): array
    {
        $municipios = trim((string) $d->municipio) !== '' ? [(string) $d->municipio] : self::municipiosDelNombre((string) $d->nombre);
        $out = [];
        foreach ($municipios as $m) {
            array_push($out, ...self::candidatos((string) $d->entidad, (string) $d->especialidad, (string) $d->numero, $m));
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public static function candidatos(string $entidad, string $especialidad, string $numero, ?string $municipio): array
    {
        $municipio = (string) preg_replace('/,?\s*d\.?\s*c\.?$/u', '', mb_strtolower(trim((string) $municipio), 'UTF-8'));
        if (trim($entidad) === '' || trim($especialidad) === '' || trim($municipio) === '' || preg_match('/^\d{3}$/', $numero) !== 1 || $numero === '000') {
            return [];
        }
        $out = [];
        foreach ([true, false] as $sinEnie) {
            $ent = self::paraTitulo($entidad, $sinEnie);
            $esp = self::paraTitulo($especialidad, $sinEnie);
            $mun = self::paraTitulo($municipio, $sinEnie);
            $out[] = "{$ent} - {$esp} {$numero} {$mun}";
            $out[] = "{$ent} {$esp} {$numero} {$mun}";
            $palabras = explode(' ', $esp);
            if (count($palabras) > 1) {
                $primera = array_shift($palabras);
                $resto = implode(' ', $palabras);
                $out[] = "{$ent} {$primera} {$numero} {$resto} {$mun}";
                $out[] = "{$ent} - {$primera} {$numero} {$resto} {$mun}";
            }
        }

        return array_values(array_unique($out));
    }

    /** Minúsculas, sin tildes (y sin "ñ" si $sinEnie), espacios colapsados. */
    private static function paraTitulo(string $texto, bool $sinEnie): string
    {
        $t = mb_strtolower($texto, 'UTF-8');
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
        if ($sinEnie) {
            $t = str_replace('ñ', 'n', $t);
        }

        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $t));
    }

    /**
     * Municipio al final del nombre, cuando el catálogo no lo trae: lo que sigue al "DE" que va
     * después de la última palabra de categoría o especialidad ("... PROMISCUO MUNICIPAL DE SAN
     * JOSÉ DE LA MONTAÑA" → "SAN JOSÉ DE LA MONTAÑA"; "... DE FAMILIA DE CARTAGENA DE INDIAS" →
     * "CARTAGENA DE INDIAS"), y también su primer tramo ("CARTAGENA"), por si el portal lo acorta.
     * Los candidatos que repite otro código se descartan (GeneradorPrefijos).
     *
     * @return list<string>
     */
    public static function municipiosDelNombre(string $nombre): array
    {
        $n = mb_strtoupper(trim($nombre), 'UTF-8');
        $palabras = array_merge(ComparadorDespachos::CATEGORIAS, ComparadorDespachos::ESPECIALIDADES, ['MUNICIPAL', 'CIRCUITO', 'CONOCIMIENTO', 'FAMILIA', 'PROMISCUO']);
        $ultimo = -1;
        $fin = 0;
        foreach (array_unique($palabras) as $p) {
            if (preg_match_all('/\b'.$p.'(?:ES|S)?\b/u', ComparadorDespachos::normalizar($n), $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [$txt, $pos]) {
                    if ($pos > $ultimo) {
                        $ultimo = $pos;
                        $fin = $pos + strlen($txt);
                    }
                }
            }
        }
        // Sobre el texto normalizado (sin tildes): los títulos tampoco las llevan.
        $resto = $ultimo < 0 ? ComparadorDespachos::normalizar($n) : substr(ComparadorDespachos::normalizar($n), $fin);
        $completo = trim((string) preg_replace('/^(?:DE|DEL)\s+/u', '', trim($resto)));
        $completo = trim((string) preg_replace('/[^A-Z0-9 ,.]/u', ' ', $completo));
        if ($completo === '' || preg_match('/\d/', $completo) === 1) {
            return [];
        }
        $primerTramo = trim((string) (preg_split('/\s+DE\s+/u', $completo) ?: [''])[0]);

        return array_values(array_unique(array_filter([$completo, $primerTramo], fn ($x) => $x !== '')));
    }
}
