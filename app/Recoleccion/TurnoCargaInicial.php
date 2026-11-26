<?php

namespace App\Recoleccion;

use App\Jobs\CargaInicialCaso;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Turno de la carga inicial (Plan 2c, Task 10): los casos pendientes viven en la tabla
 * cargas_iniciales (durable) y corre UN caso a la vez. El siguiente se encola solo cuando el
 * anterior termina (o lo devuelve por una pausa o un interruptor apagado); el comando
 * procesalia:carga-inicial (cada 5 min) retoma el turno si quedó libre o estancado.
 *
 * Orden: los registrados uno a uno (formulario) primero, luego por orden de llegada.
 * Interruptores (se miran al encolar el siguiente y al empezar cada trabajo):
 * - CARGA_INICIAL_ACTIVA=false: no corre ninguno (quedan pendientes);
 * - RECOLECCION_ACTIVA=false (interruptor general): solo corren los manuales;
 * - todos los días de 07:00 a 10:00 de Bogotá (corridas de estados y verificación de las 09:50): pausa.
 */
final class TurnoCargaInicial
{
    public const TABLA = 'cargas_iniciales';

    public const PENDIENTE = 'pendiente';

    public const EN_CURSO = 'en_curso';

    public const HECHA = 'hecha';

    /** Un turno en curso sin latido desde hace tanto se da por perdido (worker muerto). */
    public const ESTANCADO_MIN = 45;

    /** Pausa diaria, horas de Bogotá [desde, hasta). */
    public const PAUSA_DESDE = 7;

    public const PAUSA_HASTA = 10;

    /**
     * Anota los casos como pendientes (una vez por caso: un caso ya anotado, en cualquier estado,
     * no se repite) y encola el siguiente si el turno está libre.
     *
     * @param  list<int>  $casoIds
     * @return list<int> los anotados ahora
     */
    public static function encolar(array $casoIds, bool $manual): array
    {
        $ids = array_values(array_unique(array_map('intval', $casoIds)));
        if ($ids === []) {
            return [];
        }
        $existentes = array_flip(DB::table(self::TABLA)->whereIn('caso_id', $ids)->pluck('caso_id')->map(fn ($id) => (int) $id)->all());
        $nuevos = array_values(array_filter($ids, fn (int $id) => ! isset($existentes[$id])));
        $ahora = now();
        foreach (array_chunk($nuevos, 500) as $grupo) {
            DB::table(self::TABLA)->insertOrIgnore(array_map(fn (int $id) => [
                'caso_id' => $id, 'manual' => $manual, 'estado' => self::PENDIENTE, 'fase' => CargaInicialCaso::FASE_COMPLETA,
                'despues_de' => 0, 'created_at' => $ahora, 'updated_at' => $ahora,
            ], $grupo));
        }
        self::siguiente();

        return $nuevos;
    }

    /**
     * Si el turno está libre (ningún caso en curso con latido reciente), encola el siguiente caso que
     * puede correr ahora. Devuelve su caso_id, o null.
     */
    public static function siguiente(): ?int
    {
        $lock = Cache::lock('carga-inicial:turno', 30);
        if (! $lock->get()) {
            return null;
        }
        try {
            $limite = now()->subMinutes(self::ESTANCADO_MIN);
            // Estancados (el trabajo murió sin devolverlo): vuelven a pendientes con su fase y cursor.
            DB::table(self::TABLA)->where('estado', self::EN_CURSO)
                ->where(fn ($q) => $q->whereNull('en_curso_at')->orWhere('en_curso_at', '<', $limite))
                ->update(['estado' => self::PENDIENTE, 'corrida_id' => null, 'updated_at' => now()]);
            if (DB::table(self::TABLA)->where('estado', self::EN_CURSO)->exists() || ! self::puedeCorrer(true) || self::enPausa()) {
                return null;
            }
            $fila = DB::table(self::TABLA)->where('estado', self::PENDIENTE)
                ->when(! self::puedeCorrer(false), fn ($q) => $q->where('manual', true))
                ->orderByDesc('manual')->orderBy('id')->first();
            if ($fila === null) {
                return null;
            }
            $origen = $fila->origen_at === null ? now() : Carbon::parse($fila->origen_at);
            $job = new CargaInicialCaso((int) $fila->caso_id, $origen->getTimestamp());
            $job->fase = (string) $fila->fase;
            $job->despuesDe = (int) $fila->despues_de;
            DB::table(self::TABLA)->where('id', $fila->id)->update([
                'estado' => self::EN_CURSO, 'origen_at' => $origen, 'en_curso_at' => now(), 'corrida_id' => $job->corridaId, 'updated_at' => now(),
            ]);
        } finally {
            $lock->release();
        }
        // Fuera del lock: con la cola sync el trabajo corre aquí y, al terminar, pide el siguiente.
        dispatch($job);

        return $job->casoId;
    }

    /** ¿Puede correr la carga inicial de este caso ahora (interruptores y pausa)? */
    public static function puedeCorrerCaso(int $casoId): bool
    {
        $manual = (bool) DB::table(self::TABLA)->where('caso_id', $casoId)->value('manual');

        return self::puedeCorrer($manual) && ! self::enPausa();
    }

    /** Interruptores: CARGA_INICIAL_ACTIVA siempre; RECOLECCION_ACTIVA salvo un registro manual. */
    public static function puedeCorrer(bool $manual): bool
    {
        return (bool) config('fuentes.carga_inicial.activa', true)
            && ($manual || (bool) config('fuentes.recoleccion.activa', false));
    }

    public static function enPausa(?CarbonInterface $momento = null): bool
    {
        $hora = ($momento ?? now())->copy()->setTimezone(FranjaProgramada::ZONA)->hour;

        return $hora >= self::PAUSA_DESDE && $hora < self::PAUSA_HASTA;
    }

    /**
     * El trabajo sigue vivo; con $segundos, su continuación espera ese tiempo (latido adelantado).
     * $corridaId: ficha de la continuación, que pasa a tener el turno.
     */
    public static function latido(int $casoId, int $segundos = 0, ?string $fase = null, ?int $despuesDe = null, ?string $corridaId = null): void
    {
        DB::table(self::TABLA)->where('caso_id', $casoId)->update(array_filter([
            'estado' => self::EN_CURSO,
            'en_curso_at' => now()->addSeconds($segundos),
            'fase' => $fase,
            'despues_de' => $despuesDe,
            'corrida_id' => $corridaId,
            'updated_at' => now(),
        ], fn ($v) => $v !== null));
    }

    /** Devuelve el caso a pendientes (pausa o interruptor) con su fase y cursor; NO encola el siguiente. */
    public static function devolver(int $casoId, string $fase, int $despuesDe): void
    {
        DB::table(self::TABLA)->where('caso_id', $casoId)->update([
            'estado' => self::PENDIENTE, 'fase' => $fase, 'despues_de' => $despuesDe, 'corrida_id' => null, 'updated_at' => now(),
        ]);
    }

    /** El caso terminó (o se abandonó): suelta el turno y encola el siguiente. */
    public static function terminar(int $casoId): void
    {
        DB::table(self::TABLA)->where('caso_id', $casoId)->update([
            'estado' => self::HECHA, 'terminada_at' => now(), 'corrida_id' => null, 'updated_at' => now(),
        ]);
        self::siguiente();
    }

    /**
     * ¿Este trabajo (por su ficha) tiene el turno del caso? Uno viejo, duplicado o de un turno ya
     * recuperado (la recuperación cambia la ficha) termina sin trabajar.
     */
    public static function tieneTurno(int $casoId, string $corridaId): bool
    {
        return $corridaId !== '' && DB::table(self::TABLA)->where('caso_id', $casoId)->where('estado', self::EN_CURSO)
            ->where('corrida_id', $corridaId)->exists();
    }

    /** Casos con la carga inicial pendiente o en curso (recolector y resumen diario). */
    public static function pendientes(): int
    {
        return DB::table(self::TABLA)->whereIn('estado', [self::PENDIENTE, self::EN_CURSO])->count();
    }
}
