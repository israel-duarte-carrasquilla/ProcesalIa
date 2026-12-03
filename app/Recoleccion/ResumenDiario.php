<?php

namespace App\Recoleccion;

use App\Dominio\Calendario\CalendarioHabil;
use App\Enums\Rol;
use App\Fuentes\Cpnu\RitmoCpnu;
use App\Jobs\RecolectarLote;
use App\Models\User;
use App\Notifications\ResumenDiarioRecolector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Resumen diario del recolector (Plan 2c, "nunca en silencio"): un correo por día a los
 * superadministradores con la verificación de las 09:50, el déficit de capacidad de la
 * confirmación continua, el % de casos revisados en CPNU en las últimas 24 h (meta: 100 %) y el
 * ritmo de CPNU, y los trabajos fallidos desde el resumen anterior. Solo conteos.
 *
 * - El resumen del día D está listo a las 10:00 de D (después de la verificación de las 09:50) y
 *   sale en la primera ventana de HorarioComunicaciones desde entonces: el de un día hábil, ese
 *   mismo día; el de un sábado, domingo o festivo, el siguiente día hábil a las 07:00.
 * - Una sola vez por día: el día se marca solo después de encolar el correo (si falla, sigue
 *   pendiente). Los trabajos fallidos se cuentan desde el resumen anterior (no se pierden los de un
 *   fin de semana).
 * - Solo con FUENTES_AVISOS_ACTIVOS; con el interruptor apagado no se marca nada (sale al encenderlo).
 */
final class ResumenDiario
{
    public const PREFIJO_ENVIADO = 'resumen-diario:enviado:';

    public const HORA_LISTO = 10;

    /** Hora del último resumen enviado: los trabajos fallidos se cuentan desde ella. */
    public const CLAVE_ULTIMO_ENVIO = 'resumen-diario:ultimo-envio';

    /** Colas cuyos trabajos fallidos se cuentan (los nombres configurables salen de config/fuentes.php). */
    public static function colas(): array
    {
        return [
            (string) config('fuentes.recoleccion.cola', 'recoleccion'),
            RecolectarLote::COLA_PRIORITARIA,
            (string) config('fuentes.estados.cola', 'estados'),
            (string) config('fuentes.carga_inicial.cola', 'carga_inicial'),
            RecolectarLote::colaPortal(),
            RecolectarLote::colaPortalVentana(),
        ];
    }

    public function __construct(
        private readonly HorarioComunicaciones $horario = new HorarioComunicaciones,
        private readonly CalendarioHabil $calendario = new CalendarioHabil,
    ) {}

    /** Envía los resúmenes pendientes que ya tocan. Devuelve cuántos días envió. */
    public function enviarPendientes(): int
    {
        if (! (bool) config('fuentes.avisos.activos', false) || ! $this->horario->permitido(now())) {
            return 0;
        }
        $destinatarios = User::query()->activos()->whereNotNull('invitacion_aceptada_at')
            ->whereNull('organizacion_id')->where('rol', Rol::Superadmin->value)->get();
        $enviados = 0;
        foreach ($this->diasPendientes() as $dia) {
            if (Cache::has(self::PREFIJO_ENVIADO.$dia)) {
                continue;
            }
            $desde = $this->ultimoEnvio();
            if ($destinatarios->isNotEmpty()) {
                Notification::send($destinatarios, new ResumenDiarioRecolector($dia, $this->datos($dia, $desde)));
            }
            // Solo después de encolar bien: si el envío falla, el día sigue pendiente. (El comando
            // corre con withoutOverlapping: no hay dos envíos a la vez.)
            Cache::put(self::PREFIJO_ENVIADO.$dia, now()->getTimestamp(), now()->addDays(10));
            Cache::forever(self::CLAVE_ULTIMO_ENVIO, now()->getTimestamp());
            $enviados++;
        }

        return $enviados;
    }

    /**
     * Hoy (si ya pasó la hora de listo) y los días no hábiles inmediatamente anteriores (cuyo
     * resumen no pudo salir en su día), del más viejo al más nuevo.
     *
     * @return list<string> 'Y-m-d' de Bogotá
     */
    private function diasPendientes(): array
    {
        $local = now()->setTimezone('America/Bogota');
        $dias = [];
        if ($local->hour >= self::HORA_LISTO) {
            $dias[] = $local->format('Y-m-d');
        }
        $d = $local->copy()->startOfDay()->subDay();
        while (! $this->calendario->esHabil($d)) {
            $dias[] = $d->format('Y-m-d');
            $d->subDay();
        }

        return array_reverse($dias);
    }

    /** Desde cuándo contar los fallidos: el último resumen enviado, o 24 h atrás si no hay. */
    private function ultimoEnvio(): Carbon
    {
        $ts = Cache::get(self::CLAVE_ULTIMO_ENVIO);

        return is_int($ts) ? Carbon::createFromTimestamp($ts) : now()->subDay();
    }

    /** @return array<string, mixed> conteos del día */
    public function datos(string $dia, ?Carbon $fallidosDesde = null): array
    {
        $verificacion = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        $fallidos = DB::connection(config('queue.failed.database'))
            ->table((string) config('queue.failed.table', 'failed_jobs'))
            ->whereIn('queue', self::colas())
            ->where('failed_at', '>', $fallidosDesde ?? now()->subDay())
            ->count();

        return [
            'habil' => $this->calendario->esHabil(Carbon::createFromFormat('Y-m-d', $dia, 'America/Bogota')->startOfDay()),
            'verificacion' => is_array($verificacion) && ($verificacion['fecha'] ?? null) === $dia ? $verificacion : null,
            'deficit' => ConfirmacionContinua::deficitMaximoDelDia($dia),
            'fallidos' => $fallidos,
            'carga_inicial_pendientes' => TurnoCargaInicial::pendientes(),
            // Task 11: meta 100 % de los casos cada día; ritmo adaptativo de CPNU.
            'cobertura' => ConfirmacionContinua::cobertura24h(),
            'pausa_ms' => RitmoCpnu::pausaMs(),
            'capacidad_ritmo_dia' => RitmoCpnu::capacidadDiaria(),
        ];
    }
}
