<?php

namespace App\Recoleccion;

use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Bandeja de salida transaccional (tabla novedades_pendientes).
 *
 * El reconciliador llama a encolar() dentro de la misma transacción que crea la fila nueva y,
 * al confirmar, despacharIds() con ese lote. despacharPendientes() recoge lo que quedó sin
 * despachar (falla de un listener, caída del proceso); la programa la tarea 7.
 * Entrega "al menos una vez": se emite y luego se marca; los listeners deben tolerar repetidos.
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
            ->orderBy('id')
            ->limit(max(0, $limite))
            ->pluck('id')
            ->all();

        return $this->despacharIds($ids);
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

    private function despacharUna(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            // El bloqueo evita que dos procesos emitan la misma fila a la vez.
            $fila = DB::table('novedades_pendientes')->where('id', $id)->whereNull('despachada_at')->lockForUpdate()->first();
            if ($fila === null) {
                return false;
            }

            try {
                event($this->construir($fila->tipo, (string) $fila->payload));
            } catch (Throwable $e) {
                report($e);
                DB::table('novedades_pendientes')->where('id', $id)->update([
                    'intentos' => (int) $fila->intentos + 1,
                    'ultimo_error' => mb_substr($e::class.': '.$e->getMessage(), 0, 2000),
                ]);

                return false;
            }

            DB::table('novedades_pendientes')->where('id', $id)->update([
                'despachada_at' => now(),
                'intentos' => (int) $fila->intentos + 1,
            ]);

            return true;
        });
    }

    private function construir(string $tipo, string $payload): object
    {
        if (! in_array($tipo, self::TIPOS, true)) {
            throw new RuntimeException("Tipo de novedad no permitido: {$tipo}");
        }

        return new $tipo(...json_decode($payload, true, 8, JSON_THROW_ON_ERROR));
    }
}
