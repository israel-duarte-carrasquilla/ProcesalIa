<?php

namespace App\Recoleccion;

use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Bandeja de salida transaccional (tabla novedades_pendientes).
 *
 * El reconciliador llama a encolar() dentro de la misma transacción que crea la fila nueva y,
 * al confirmar, despacharIds() con ese lote. despacharPendientes() recoge lo que quedó sin
 * despachar (falla de un listener, caída del proceso); la corre procesalia:despachar-novedades.
 * Entrega "al menos una vez" (ver despacharUna): los listeners deben ser idempotentes.
 */
class DespachadorNovedades
{
    /** Eventos que se pueden reconstruir desde la bandeja (nunca se instancia otra clase). */
    public const TIPOS = [
        InstanciaNueva::class,
        ActuacionNueva::class,
        PublicacionNueva::class,
        ActuacionActualizada::class,
    ];

    public const MAX_INTENTOS = 10;

    public const PLAZO_RECLAMO_MINUTOS = 10;

    /** Guarda el evento; llamar dentro de la transacción que crea la fila. Devuelve el id. */
    public static function encolar(object $evento): int
    {
        if (! in_array($evento::class, self::TIPOS, true)) {
            throw new RuntimeException('Tipo de novedad no permitido: '.$evento::class);
        }

        return (int) DB::table('novedades_pendientes')->insertGetId([
            'tipo' => $evento::class,
            'payload' => json_encode(get_object_vars($evento), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'intentos' => 0,
        ]);
    }

    /** Despacha hasta $limite novedades pendientes, en orden. Devuelve cuántas se emitieron. */
    public function despacharPendientes(int $limite = 100): int
    {
        $ids = DB::table('novedades_pendientes')
            ->whereNull('despachada_at')
            ->where('intentos', '<', self::MAX_INTENTOS)
            ->where(fn ($q) => $q->whereNull('reclamada_at')->orWhere('reclamada_at', '<=', now()->subMinutes(self::PLAZO_RECLAMO_MINUTOS)))
            ->orderBy('id')
            ->limit(max(0, $limite))
            ->pluck('id')
            ->all();

        return $this->despacharIds($ids);
    }

    /** Novedades sin despachar que aún se reintentarán (para la página del recolector). */
    public function pendientes(): int
    {
        return DB::table('novedades_pendientes')
            ->whereNull('despachada_at')
            ->where('intentos', '<', self::MAX_INTENTOS)
            ->count();
    }

    /** Novedades que agotaron los intentos sin despacharse (para la página del recolector). */
    public function agotadas(): int
    {
        return DB::table('novedades_pendientes')
            ->whereNull('despachada_at')
            ->where('intentos', '>=', self::MAX_INTENTOS)
            ->count();
    }

    /** @param  list<int>  $ids */
    public function despacharIds(array $ids): int
    {
        $emitidas = 0;
        foreach ($ids as $id) {
            if ($this->despacharUna((int) $id)) {
                $emitidas++;
            }
        }

        return $emitidas;
    }

    /**
     * 1. Reclamar (un UPDATE atómico: solo un proceso gana; cuenta el intento).
     * 2. Emitir fuera de toda transacción (los listeners no alargan bloqueos).
     * 3. Marcar despachada, o liberar el reclamo y guardar el error para reintentar.
     * Si el proceso muere entre 1 y 3, la fila se retoma pasado PLAZO_RECLAMO_MINUTOS y puede
     * emitirse otra vez: entrega al menos una vez; los listeners deben ser idempotentes.
     */
    private function despacharUna(int $id): bool
    {
        $ahora = now();
        $reclamada = DB::table('novedades_pendientes')
            ->where('id', $id)
            ->whereNull('despachada_at')
            ->where('intentos', '<', self::MAX_INTENTOS)
            ->where(fn ($q) => $q->whereNull('reclamada_at')->orWhere('reclamada_at', '<=', $ahora->copy()->subMinutes(self::PLAZO_RECLAMO_MINUTOS)))
            ->update(['reclamada_at' => $ahora, 'intentos' => DB::raw('intentos + 1')]);
        if ($reclamada !== 1) {
            return false;
        }
        $fila = DB::table('novedades_pendientes')->where('id', $id)->first();

        try {
            event($this->construir($fila->tipo, (string) $fila->payload));
        } catch (Throwable $e) {
            report($e);
            DB::table('novedades_pendientes')->where('id', $id)->update([
                'reclamada_at' => null,
                'ultimo_error' => mb_substr($e::class.': '.$e->getMessage(), 0, 2000),
            ]);
            if ((int) $fila->intentos >= self::MAX_INTENTOS) {
                // Último intento: se avisa una sola vez (no se vuelve a reclamar).
                Log::critical("Novedad {$id} ({$fila->tipo}) agotó ".self::MAX_INTENTOS.' intentos y no se despachará.', [
                    'error' => mb_substr($e->getMessage(), 0, 500),
                ]);
            }

            return false;
        }

        DB::table('novedades_pendientes')->where('id', $id)->update(['despachada_at' => now(), 'reclamada_at' => null]);

        return true;
    }

    private function construir(string $tipo, string $payload): object
    {
        if (! in_array($tipo, self::TIPOS, true)) {
            throw new RuntimeException("Tipo de novedad no permitido: {$tipo}");
        }

        return new $tipo(...json_decode($payload, true, 8, JSON_THROW_ON_ERROR));
    }
}
