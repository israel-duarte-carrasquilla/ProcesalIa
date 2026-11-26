<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use App\Models\Revision;
use App\Models\Seguimiento;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Barrido matutino (requisito del dueño): todos los casos con seguimiento activo se consultan
 * en ambas fuentes entre las 08:00 y las 09:00 de Bogotá, todos los días.
 *
 * - 08:00: despachar() encola lotes con todos los casos, primero los que llevan más tiempo sin
 *   una consulta correcta (el mínimo, entre fuentes, de su última revisión ok/sin_cambios; los
 *   nunca consultados van primero). No se omite por lotes pendientes (es la garantía del día).
 *   La corrida de cada hora no corre en la hora de las 08:00 (routes/console.php).
 * - 09:00: verificar() cuenta, por fuente, los casos sin revisión correcta desde las 08:00
 *   (solo los seguidos desde antes de las 08:00, ver casosActivosDesde()). Si
 *   falta alguno, o si los casos no caben en una hora con el ritmo actual, deja un `critical`
 *   en el log, solo con conteos. El resultado queda en la caché para /plataforma/recolector.
 *
 * Capacidad (docs/runbook.md §8.1): casos por hora = 3600 / segundos por caso, con un solo
 * worker de recolección (el cron usa flock -n: nunca hay dos).
 */
final class BarridoMatutino
{
    public const ZONA = 'America/Bogota';

    public const HORA = 8;

    public const CLAVE_DESPACHO = 'barrido-matutino:despacho';

    public const CLAVE_RESULTADO = 'barrido-matutino:resultado';

    public function __construct(private readonly PlanificadorRecoleccion $planificador) {}

    /** La hora del barrido (08:00-08:59 en Bogotá): la corrida de cada hora no corre. */
    public static function enHoraDelBarrido(): bool
    {
        return now()->setTimezone(self::ZONA)->hour === self::HORA;
    }

    /** 08:00 de Bogotá del día en curso (en Bogotá), en UTC. */
    public static function inicioDeHoy(): Carbon
    {
        return now()->setTimezone(self::ZONA)->startOfDay()->setHour(self::HORA)->utc();
    }

    public static function segundosPorCaso(): float
    {
        return max(0.1, (float) config('fuentes.barrido.segundos_por_caso', 10));
    }

    /** Casos que caben en 60 min con un worker. */
    public static function capacidadPorHora(): int
    {
        return (int) floor(3600 / self::segundosPorCaso());
    }

    public static function minutosEstimados(int $casos): int
    {
        return (int) round($casos * self::segundosPorCaso() / 60);
    }

    /** Encola el barrido. Devuelve cuántos lotes encoló. */
    public function despachar(): int
    {
        $ids = $this->casosOrdenados();
        $tamano = max(1, (int) config('fuentes.recoleccion.lote', 10));
        $lotes = array_chunk($ids, $tamano);
        foreach ($lotes as $lote) {
            RecolectarLote::dispatch($lote, ReconciliadorCaso::FUENTES);
        }
        Cache::forever(self::CLAVE_DESPACHO, [
            'fecha' => now()->setTimezone(self::ZONA)->format('Y-m-d'),
            'despachado_at' => now()->toIso8601String(),
            'casos' => count($ids),
            'lotes' => count($lotes),
        ]);
        Log::info('Barrido matutino encolado.', ['casos' => count($ids), 'lotes' => count($lotes)]);

        return count($lotes);
    }

    /**
     * Casos con seguimiento activo, primero los que llevan más tiempo sin consulta correcta.
     *
     * @return list<int>
     */
    public function casosOrdenados(): array
    {
        $ids = $this->planificador->casosConSeguimientoActivo();
        $ultimas = [];
        foreach (array_chunk($ids, 500) as $parte) {
            Revision::query()->toBase()
                ->whereIn('caso_id', $parte)
                ->whereIn('fuente', ReconciliadorCaso::FUENTES)
                ->whereIn('resultado', ['ok', 'sin_cambios'])
                ->groupBy('caso_id', 'fuente')
                ->selectRaw('caso_id, fuente, max(inicio) as ultima')
                ->get()
                ->each(function ($f) use (&$ultimas) {
                    $ultimas[(int) $f->caso_id][$f->fuente] = Carbon::parse($f->ultima)->getTimestamp();
                });
        }
        // Una fuente nunca consultada cuenta como 0 (lo más antiguo).
        $clave = fn (int $id) => min(array_map(fn (string $f) => $ultimas[$id][$f] ?? 0, ReconciliadorCaso::FUENTES));
        usort($ids, fn (int $a, int $b) => [$clave($a), $a] <=> [$clave($b), $b]);

        return $ids;
    }

    /**
     * Casos con un seguimiento activo hoy que ya existía a las 08:00 y no cambió después (un
     * seguimiento creado o reactivado después de las 08:00 no estaba en el barrido). Un cambio
     * de alias después de las 08:00 también lo deja fuera ese día, salvo que otra organización
     * siga el caso desde antes.
     *
     * @return list<int>
     */
    private function casosActivosDesde(Carbon $desde): array
    {
        return Seguimiento::sinAislamiento()
            ->activoHoy()
            ->where('created_at', '<=', $desde)
            ->where('updated_at', '<=', $desde)
            ->distinct()
            ->orderBy('caso_id')
            ->pluck('caso_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Verificación de las 09:00: casos sin revisión correcta por fuente desde las 08:00 (Bogotá).
     *
     * @return array<string, mixed>
     */
    public function verificar(): array
    {
        $desde = self::inicioDeHoy();
        $ids = $this->casosActivosDesde($desde);
        $consultados = [];
        foreach (ReconciliadorCaso::FUENTES as $fuente) {
            $consultados[$fuente] = 0;
            foreach (array_chunk($ids, 500) as $parte) {
                $consultados[$fuente] += Revision::query()
                    ->whereIn('caso_id', $parte)->where('fuente', $fuente)
                    ->whereIn('resultado', ['ok', 'sin_cambios'])->where('inicio', '>=', $desde)
                    ->distinct()->count('caso_id');
            }
        }
        $faltan = array_map(fn (int $n) => count($ids) - $n, $consultados);
        $capacidad = self::capacidadPorHora();

        $res = [
            'fecha' => $desde->copy()->setTimezone(self::ZONA)->format('Y-m-d'),
            'desde' => $desde->toIso8601String(),
            'verificado_at' => now()->toIso8601String(),
            'casos' => count($ids),
            'consultados' => $consultados,
            'faltan' => $faltan,
            'a_tiempo' => array_sum($faltan) === 0,
            'capacidad' => $capacidad,
            'minutos_estimados' => self::minutosEstimados(count($ids)),
            'excede_capacidad' => count($ids) > $capacidad,
        ];
        Cache::forever(self::CLAVE_RESULTADO, $res);

        if (! $res['a_tiempo'] || $res['excede_capacidad']) {
            // Solo conteos: nunca radicados ni ids de casos.
            Log::critical('Barrido matutino: casos sin consultar a las 09:00 (Bogotá) o fuera de capacidad.', [
                'fecha' => $res['fecha'],
                'casos' => $res['casos'],
                'faltan' => $faltan,
                'capacidad' => $capacidad,
                'minutos_estimados' => $res['minutos_estimados'],
                'excede_capacidad' => $res['excede_capacidad'],
            ]);
        }

        return $res;
    }
}
