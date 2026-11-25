<?php

declare(strict_types=1);

namespace App\Dominio\Calendario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Festivos de Colombia (Ley 51 de 1983). Lógica pura, sin I/O.
 */
final class Festivos
{
    /** @var array<int, list<string>> */
    private static array $cache = [];

    /**
     * @return list<string> fechas Y-m-d ordenadas
     */
    public static function delAnio(int $anio): array
    {
        if (isset(self::$cache[$anio])) {
            return self::$cache[$anio];
        }

        $fechas = [];

        // Fijos.
        foreach ([[1, 1], [5, 1], [7, 20], [8, 7], [12, 8], [12, 25]] as [$mes, $dia]) {
            $fechas[] = self::fecha($anio, $mes, $dia)->format('Y-m-d');
        }

        // Trasladables al lunes siguiente.
        foreach ([[1, 6], [3, 19], [6, 29], [8, 15], [10, 12], [11, 1], [11, 11]] as [$mes, $dia]) {
            $fechas[] = self::alLunes(self::fecha($anio, $mes, $dia))->format('Y-m-d');
        }

        // Basados en la Pascua.
        $pascua = self::pascua($anio);
        $fechas[] = $pascua->modify('-3 days')->format('Y-m-d'); // Jueves Santo
        $fechas[] = $pascua->modify('-2 days')->format('Y-m-d'); // Viernes Santo
        $fechas[] = $pascua->modify('+43 days')->format('Y-m-d'); // Ascensión (lunes)
        $fechas[] = $pascua->modify('+64 days')->format('Y-m-d'); // Corpus Christi (lunes)
        $fechas[] = $pascua->modify('+71 days')->format('Y-m-d'); // Sagrado Corazón (lunes)

        // Un festivo trasladado puede coincidir con uno de Pascua (p. ej. 2025-06-30).
        $fechas = array_values(array_unique($fechas));
        sort($fechas);

        return self::$cache[$anio] = $fechas;
    }

    /** Domingo de Pascua (algoritmo gregoriano anónimo, Meeus/Jones/Butcher). */
    public static function pascua(int $anio): DateTimeImmutable
    {
        $a = $anio % 19;
        $b = intdiv($anio, 100);
        $c = $anio % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return self::fecha($anio, $mes, $dia);
    }

    private static function alLunes(DateTimeImmutable $fecha): DateTimeImmutable
    {
        $diaSemana = (int) $fecha->format('N'); // 1 = lunes ... 7 = domingo
        $suma = (8 - $diaSemana) % 7;

        return $suma === 0 ? $fecha : $fecha->modify("+{$suma} days");
    }

    private static function fecha(int $anio, int $mes, int $dia): DateTimeImmutable
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setDate($anio, $mes, $dia)
            ->setTime(0, 0);
    }
}
