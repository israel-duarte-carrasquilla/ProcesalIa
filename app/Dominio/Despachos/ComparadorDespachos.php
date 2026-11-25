<?php

declare(strict_types=1);

namespace App\Dominio\Despachos;

/**
 * ¿El texto de una publicación (título/extracto) nombra el despacho judicial que CPNU da?
 * Sin I/O.
 *
 * - Normaliza: sin tildes, mayúsculas, espacios colapsados.
 * - Ordinales MASCULINOS y algunos cardinales a número (PRIMERO=1, DECIMO PRIMERO=11, ONCE=11,
 *   VIGESIMO TERCERO=23, ...; 1–30). Los femeninos ("SEGUNDA instancia", "SALA PRIMERA") no
 *   son números de despacho. Los ceros a la izquierda no cuentan (001 = 1). Se quita la S final.
 *   Los cardinales solo de 11 a 30 ("DOS DIAS", "TRES" son frecuentes en el texto libre).
 * - Se descartan solo palabras de relleno (DE, DEL, LA, EL, LOS, LAS, Y, ORALIDAD, ORAL, PARA,
 *   CON, FUNCION). MUNICIPAL, DESCONGESTION, CIRCUITO, CONOCIMIENTO, etc. son significativas.
 * - En el texto se ignoran números de 4 o más dígitos y secuencias tipo radicado o fecha
 *   (2024-00011-00, 19-05-2026): nunca cuentan como número de despacho.
 *
 * Coincide si el texto tiene una ventana corta (tokens significativos del nombre + 3) que
 * contiene TODOS los tokens significativos del nombre de CPNU, en cualquier orden, sin nada que
 * delate otro despacho (ver cabeEnVentana). Ante la duda, no coincide.
 */
final class ComparadorDespachos
{
    private const HOLGURA = 3;

    private const RELLENO = ['DE', 'DEL', 'LA', 'EL', 'LOS', 'LAS', 'Y', 'ORALIDAD', 'ORAL', 'PARA', 'CON', 'FUNCION'];

    /** Encabezan el nombre de un despacho: un segundo encabezado corta la ventana. */
    public const ENCABEZADOS = ['JUZGADO', 'TRIBUNAL', 'CORTE'];

    /** Categorías (ya sin S final). Si aparece una que el nombre de CPNU no tiene, corta la ventana. */
    public const CATEGORIAS = [
        'MUNICIPAL', 'CIRCUITO', 'PEQUENA', 'CAUSA', 'PROMISCUO', 'COMPETENCIA', 'MULTIPLE',
        'EJECUCION', 'ESPECIALIZADO', 'DESCONGESTION', 'ADOLESCENTE', 'GARANTIA', 'CONOCIMIENTO',
        'TRIBUNAL', 'SUPERIOR', 'SALA', 'CORTE', 'SUPREMA', 'CONSEJO',
    ];

    /** Especialidades (ya sin S final). Igual que las categorías. */
    public const ESPECIALIDADES = [
        'CIVIL', 'FAMILIA', 'LABORAL', 'PENAL', 'ADMINISTRATIVO', 'AGRARIO', 'COMERCIAL',
        'RESTITUCION', 'TIERRA', 'CONSTITUCIONAL', 'DISCIPLINARIO', 'CONTENCIOSO',
    ];

    private const UNIDADES = [
        'PRIMERO' => 1, 'PRIMER' => 1, 'SEGUNDO' => 2, 'TERCERO' => 3, 'TERCER' => 3,
        'CUARTO' => 4, 'QUINTO' => 5, 'SEXTO' => 6, 'SEPTIMO' => 7, 'SETIMO' => 7,
        'OCTAVO' => 8, 'NOVENO' => 9,
    ];

    private const DECENAS = [
        'DECIMO' => 10, 'VIGESIMO' => 20, 'TRIGESIMO' => 30,
    ];

    private const SUELTOS = [
        'UNDECIMO' => 11, 'DUODECIMO' => 12,
        'ONCE' => 11, 'DOCE' => 12, 'TRECE' => 13, 'CATORCE' => 14, 'QUINCE' => 15,
        'DIECISEIS' => 16, 'DIECISIETE' => 17, 'DIECIOCHO' => 18, 'DIECINUEVE' => 19,
        'VEINTE' => 20, 'VEINTIUNO' => 21, 'VEINTIUN' => 21, 'VEINTIDOS' => 22, 'VEINTITRES' => 23,
        'VEINTICUATRO' => 24, 'VEINTICINCO' => 25, 'VEINTISEIS' => 26, 'VEINTISIETE' => 27,
        'VEINTIOCHO' => 28, 'VEINTINUEVE' => 29, 'TREINTA' => 30,
    ];

    public static function normalizar(string $texto): string
    {
        $t = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ]);
        $t = strtoupper($t);

        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    /** @return list<string> tokens significativos, en orden (números como "1", "11"). */
    public static function tokens(string $texto): array
    {
        $t = str_replace('_', ' ', self::normalizar($texto));
        // Radicados, fechas y números largos no son números de despacho.
        $t = (string) preg_replace('/\d+(?:\s*[-\/.]\s*\d+){2,}/', ' ', $t);
        $t = (string) preg_replace('/\d{4,}/', ' ', $t);
        $palabras = preg_split('/[^A-Z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $out = [];
        $n = count($palabras);
        for ($i = 0; $i < $n; $i++) {
            $w = $palabras[$i];
            if (in_array($w, self::RELLENO, true)) {
                continue;
            }
            if (ctype_digit($w)) {
                $out[] = (string) (int) $w;

                continue;
            }
            $numero = self::numeroDePalabra($w);
            if ($numero === null && isset(self::DECENAS[$w])) {
                $numero = self::DECENAS[$w];
                if ($i + 1 < $n && isset(self::UNIDADES[$palabras[$i + 1]])) {
                    $numero += self::UNIDADES[$palabras[++$i]];
                }
            }
            // Plurales: se quita la S final ("COMPETENCIAS MULTIPLES" ~ "COMPETENCIA MULTIPLE").
            $out[] = $numero !== null ? (string) $numero : (strlen($w) > 3 && str_ends_with($w, 'S') ? substr($w, 0, -1) : $w);
        }

        return $out;
    }

    public static function coincide(string $nombreCpnu, string $texto): bool
    {
        $requeridos = array_values(array_unique(self::tokens($nombreCpnu)));
        if ($requeridos === []) {
            return false;
        }
        $numeros = array_values(array_filter($requeridos, 'ctype_digit'));
        $tokens = self::tokens($texto);
        $max = count($requeridos) + self::HOLGURA;
        $n = count($tokens);

        for ($i = 0; $i < $n; $i++) {
            if (! in_array($tokens[$i], $requeridos, true)) {
                continue;
            }
            $faltan = array_flip($requeridos);
            $vistos = [];
            $encabezados = 0;
            for ($j = $i; $j < $n && $j - $i < $max; $j++) {
                $tok = $tokens[$j];
                if (! self::cabeEnVentana($tok, $requeridos, $numeros, $vistos, $encabezados)) {
                    break;
                }
                unset($faltan[$tok]);
                if ($faltan === []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * La ventana se corta (posible segundo nombre de despacho) ante: un número distinto del
     * del nombre; una categoría o especialidad que el nombre no tiene; un segundo encabezado
     * (JUZGADO/TRIBUNAL/CORTE); o una palabra repetida.
     *
     * @param  list<string>  $requeridos
     * @param  list<string>  $numeros
     * @param  array<string, true>  $vistos
     */
    private static function cabeEnVentana(string $tok, array $requeridos, array $numeros, array &$vistos, int &$encabezados): bool
    {
        if (isset($vistos[$tok])) {
            return false;
        }
        $vistos[$tok] = true;
        if (ctype_digit($tok)) {
            return $numeros === [] || in_array($tok, $numeros, true);
        }
        if (in_array($tok, self::ENCABEZADOS, true) && ++$encabezados > 1) {
            return false;
        }
        $clase = in_array($tok, self::CATEGORIAS, true) || in_array($tok, self::ESPECIALIDADES, true);

        return ! $clase || in_array($tok, $requeridos, true);
    }

    private static function numeroDePalabra(string $w): ?int
    {
        if (isset(self::UNIDADES[$w])) {
            return self::UNIDADES[$w];
        }
        if (isset(self::SUELTOS[$w])) {
            return self::SUELTOS[$w];
        }
        // Ordinal compuesto escrito junto: DECIMOPRIMERO, VIGESIMOTERCERA...
        foreach (self::DECENAS as $decena => $valor) {
            $resto = str_starts_with($w, $decena) ? substr($w, strlen($decena)) : '';
            if ($resto !== '' && isset(self::UNIDADES[$resto])) {
                return $valor + self::UNIDADES[$resto];
            }
        }

        return null;
    }
}
