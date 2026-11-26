<?php

namespace App\Presentacion;

use Carbon\CarbonInterface;

/** Textos de la ficha del caso (sin I/O). Las vistas pasan la zona de config('app.display_timezone'). */
final class FichaCaso
{
    public const ZONA = 'America/Bogota';

    private const ORIGENES = [
        'cpnu_fijacion' => 'Fijación en CPNU',
        'portal_estado' => 'Estado del portal',
        'propia' => 'Propia',
        'estado_pdf' => 'Estado leído (PDF)',
    ];

    private const CONFIANZAS = [
        'seguro' => 'Seguro',
        'alta' => 'Alta',
        'por_revisar' => 'Por revisar',
    ];

    public static function origenFijacion(?string $origen): string
    {
        return self::ORIGENES[$origen] ?? 'Por confirmar';
    }

    public static function porConfirmar(?string $origen): bool
    {
        return ! isset(self::ORIGENES[$origen]);
    }

    /** Fecha sin hora (cast 'date'): se formatea tal cual, nunca se cambia de zona (no se corre un día). */
    public static function fecha(?CarbonInterface $fecha): string
    {
        return $fecha === null ? '—' : $fecha->format('d/m/Y');
    }

    /** Momento guardado en UTC, mostrado en la zona de presentación. */
    public static function fechaHora(?CarbonInterface $momento, string $zona = self::ZONA): string
    {
        return $momento === null ? '—' : $momento->copy()->setTimezone($zona)->format('d/m/Y H:i');
    }

    public static function termino(?CarbonInterface $inicio, ?CarbonInterface $fin): string
    {
        return match (true) {
            $inicio !== null && $fin !== null => self::fecha($inicio).' – '.self::fecha($fin),
            $inicio !== null => 'desde '.self::fecha($inicio),
            $fin !== null => 'hasta '.self::fecha($fin),
            default => '—',
        };
    }

    public static function confianza(string $valor): string
    {
        return self::CONFIANZAS[$valor] ?? ucfirst(str_replace('_', ' ', $valor));
    }

    public static function rol(?string $tipoSujeto): string
    {
        $rol = trim((string) $tipoSujeto);

        return $rol === '' ? 'Sin rol' : $rol;
    }
}
