<?php

namespace App\Recoleccion;

use Illuminate\Support\Facades\Cache;

/**
 * Conteos de una corrida de estados (solo números: nunca radicados ni nombres). Los de despacho
 * los pone CorridaEstados; los de cada juzgado, sus trabajos DescargarEstadoDespacho, que suman en
 * la caché con el id de la corrida (conTrabajos() los lee: completos si la corrida fue en línea,
 * o los de los trabajos ya terminados si fue a la cola).
 */
final class ResumenCorrida
{
    public const CAMPOS = [
        'juzgados', 'estadosEncontrados', 'estadosLeidos', 'estadosIncompletos', 'filasSeguidas',
        'casosPrioritaria', 'sinFormato', 'sinPrefijo', 'porRadicado', 'fallidos', 'prefijoSinResultados',
    ];

    private const TTL_HORAS = 48;

    /** Juzgados con prefijo cuyo estado se buscó (un trabajo por juzgado). */
    public int $juzgados = 0;

    public int $estadosEncontrados = 0;

    public int $estadosLeidos = 0;

    public int $estadosIncompletos = 0;

    public int $filasSeguidas = 0;

    public int $casosPrioritaria = 0;

    public int $sinFormato = 0;

    public int $sinPrefijo = 0;

    /** Casos mandados a revisión por radicado. */
    public int $porRadicado = 0;

    /** Juzgados cuyo estado no se pudo consultar (portal caído, sin PDF...): van por radicado. */
    public int $fallidos = 0;

    /** Juzgados cuyo último estado leído es viejo (o nunca): sus casos fueron también por radicado. */
    public int $prefijoSinResultados = 0;

    public function __construct(public readonly string $corridaId, public readonly string $dia) {}

    /** Suma un conteo de un trabajo de la corrida $corridaId (sin id: no hace nada). */
    public static function sumar(?string $corridaId, string $campo, int $n = 1): void
    {
        if ($corridaId === null || $n === 0) {
            return;
        }
        $clave = self::clave($corridaId, $campo);
        Cache::add($clave, 0, now()->addHours(self::TTL_HORAS));
        Cache::increment($clave, $n);
    }

    /** Copia con los conteos propios más los que sumaron los trabajos. */
    public function conTrabajos(): self
    {
        $copia = clone $this;
        foreach (self::CAMPOS as $campo) {
            $copia->{$campo} += (int) Cache::get(self::clave($this->corridaId, $campo), 0);
        }

        return $copia;
    }

    private static function clave(string $corridaId, string $campo): string
    {
        return "corrida-estados:{$corridaId}:{$campo}";
    }
}
