<?php

namespace App\Presentacion;

/** Textos de la página del recolector (sin I/O). */
final class EstadoRecolector
{
    private const RESULTADOS = [
        'ok' => 'Correcta',
        'sin_cambios' => 'Sin cambios',
        'error' => 'Error',
    ];

    /** "1 h 12 min"; null = incidente abierto ("en curso"). */
    public static function duracion(?int $segundos): string
    {
        if ($segundos === null) {
            return 'en curso';
        }
        if ($segundos < 60) {
            return 'menos de 1 min';
        }

        $minutos = intdiv($segundos, 60);
        $partes = array_filter([
            'd' => intdiv($minutos, 1440),
            'h' => intdiv($minutos % 1440, 60),
            'min' => $minutos % 60,
        ]);

        return implode(' ', array_map(fn (string $u, int $n) => "{$n} {$u}", array_keys($partes), $partes));
    }

    public static function posibleBloqueo(?int $status): bool
    {
        return in_array($status, [403, 429], true);
    }

    public static function estadoHttp(?int $status): string
    {
        if ($status === null) {
            return '—';
        }

        return self::posibleBloqueo($status) ? "{$status} (posible bloqueo)" : (string) $status;
    }

    public static function resultado(string $resultado): string
    {
        return self::RESULTADOS[$resultado] ?? $resultado;
    }
}
