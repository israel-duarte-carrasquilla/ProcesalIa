<?php

namespace App\Fuentes\Cpnu;

use App\Fuentes\PausaCompartida;
use Illuminate\Support\Facades\Cache;

/**
 * Ritmo adaptativo de CPNU (Plan 2c, Task 11). Estado en la caché, compartido por todos los
 * workers (un solo canal, CanalCpnu):
 *
 * - La pausa entre peticiones empieza en CPNU_PAUSA_MS (la base).
 * - Por cada CPNU_RITMO_HORAS sin 403/429 baja 10 %, hasta CPNU_PAUSA_MIN_MS (el piso; nunca
 *   mayor que la base). Se calcula al leer: pausa = max(piso, pausa_desde × 0,9^pasos), con
 *   pasos = horas desde el último cambio / CPNU_RITMO_HORAS (sin escrituras en cada lectura).
 * - Con un 403/429 (LimiteCpnu::activar()) sube de inmediato a max(actual × 2, base), con tope
 *   MAX_MS, y el enfriamiento de siempre aplica.
 * - Si cambia CPNU_PAUSA_MS, el estado se reinicia en la nueva base.
 *
 * También guarda la hora de la última petición (para pausar entre peticiones de instancias
 * distintas del cliente: hay uno por caso) y la latencia media (media móvil) de CPNU, que da la
 * capacidad diaria estimada de la revisión ligera (una petición por radicado).
 */
final class RitmoCpnu
{
    public const CLAVE = 'cpnu-ritmo';

    public const PASO = 0.9;

    /** Tope: un lote (300 s, presupuesto 240 s) debe alcanzar a hacer varios casos. */
    public const MAX_MS = 20000;

    /** Latencia supuesta mientras no hay medida. */
    public const LATENCIA_POR_DEFECTO_MS = 1000;

    /** Fracción útil del día (margen por reinicios de workers). */
    public const USO_DIA = 0.9;

    public static function base(): int
    {
        return max(0, (int) config('fuentes.cpnu.pausa_ms', 1000));
    }

    public static function piso(): int
    {
        return min(self::base(), max(0, (int) config('fuentes.cpnu.pausa_min_ms', 1500)));
    }

    /** @return array{pausa: int, desde: int, base: int} */
    private static function estado(): array
    {
        $base = self::base();
        $nuevo = ['pausa' => $base, 'desde' => now()->getTimestamp(), 'base' => $base];
        Cache::add(self::CLAVE, $nuevo, now()->addDays(30));
        $e = Cache::get(self::CLAVE);
        if (! is_array($e) || ($e['base'] ?? null) !== $base) {
            Cache::put(self::CLAVE, $nuevo, now()->addDays(30));

            return $nuevo;
        }

        return $e;
    }

    /** Pausa actual entre peticiones a CPNU, en ms. */
    public static function pausaMs(): int
    {
        $e = self::estado();
        $horas = max(0.01, (float) config('fuentes.cpnu.ritmo_horas', 2));
        $pasos = (int) floor(max(0, now()->getTimestamp() - $e['desde']) / ($horas * 3600));
        $pausa = $pasos > 200 ? 0 : (int) round($e['pausa'] * (self::PASO ** $pasos));

        return max(self::piso(), min($pausa, (int) $e['pausa']));
    }

    /** CPNU respondió 403/429: la pausa sube de inmediato a max(actual × 2, base). */
    public static function limitado(): void
    {
        $actual = self::pausaMs();
        $nueva = min(self::MAX_MS, max($actual * 2, self::base()));
        Cache::put(self::CLAVE, ['pausa' => $nueva, 'desde' => now()->getTimestamp(), 'base' => self::base()], now()->addDays(30));
    }

    /** Milisegundos que faltan para poder pedir (pausa actual desde la última petición a CPNU). */
    public static function esperaMs(): int
    {
        return PausaCompartida::esperaMs('cpnu', self::pausaMs());
    }

    /** Espera lo que falte de la pausa actual. */
    public static function esperar(): void
    {
        PausaCompartida::esperar('cpnu', self::pausaMs());
    }

    /** Anota una petición (también una falla de conexión, con $latenciaMs null). */
    public static function registrarPeticion(?int $latenciaMs): void
    {
        PausaCompartida::registrar('cpnu', $latenciaMs);
    }

    /** Latencia media medida de CPNU (ms); null sin medida. */
    public static function latenciaMs(): ?int
    {
        return PausaCompartida::latenciaMs('cpnu');
    }

    /** Casos por día de la revisión ligera: 86400 × 0,9 / (pausa + latencia media). */
    public static function capacidadDiaria(): int
    {
        $ms = self::pausaMs() + (self::latenciaMs() ?? self::LATENCIA_POR_DEFECTO_MS);

        return (int) floor(86400 * self::USO_DIA / max(0.1, $ms / 1000));
    }
}
