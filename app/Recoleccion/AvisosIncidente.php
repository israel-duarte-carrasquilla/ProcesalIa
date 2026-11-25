<?php

namespace App\Recoleccion;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\IncidenteFuente;
use App\Models\User;
use App\Notifications\FuenteCaida;
use App\Notifications\FuenteRestablecida;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Notification as Aviso;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Envía los avisos de caída y restablecimiento a todos los usuarios activos, por la cola y en
 * tandas de config('fuentes.avisos.por_minuto') por minuto.
 *
 * - Exactamente una vez: marcar el aviso (UPDATE condicional) y encolar los correos van en una
 *   sola transacción. La cola de producción es `database` en la MISMA base de datos, así que las
 *   filas de `jobs` se confirman o se deshacen junto con la marca.
 * - Sin solapes: la clave de caché SIGUIENTE_LIBRE guarda el primer minuto libre para correos de
 *   avisos. Cada aviso empieza en max(ahora, ese minuto) y lo corre al final de sus tandas, de modo
 *   que los avisos juntos nunca pasan de por_minuto (y el restablecimiento siempre sale después de
 *   las tandas de caída). Si la caché se borra, se vuelve a empezar desde "ahora".
 * Quién decide CUÁNDO se avisa es MonitorDisponibilidad.
 */
class AvisosIncidente
{
    public const SIGUIENTE_LIBRE = 'avisos-fuentes:siguiente-minuto-libre';

    public function caida(IncidenteFuente $inc): int
    {
        return DB::transaction(function () use ($inc) {
            if (IncidenteFuente::whereKey($inc->id)->whereNull('aviso_caida_at')->update(['aviso_caida_at' => now()]) !== 1) {
                return 0;
            }
            $n = $this->enviar(fn () => new FuenteCaida($inc->fuente, $inc->inicio_at));
            IncidenteFuente::whereKey($inc->id)->update(['usuarios_avisados' => $n]);

            return $n;
        });
    }

    public function restablecimiento(IncidenteFuente $inc): int
    {
        return DB::transaction(function () use ($inc) {
            if ($this->pendienteDeRestablecimiento($inc)->update(['aviso_restablecimiento_at' => now()]) !== 1) {
                return 0;
            }
            $n = $this->enviar(fn () => new FuenteRestablecida($inc->fuente, $inc->inicio_at, (int) $inc->duracion_segundos));
            IncidenteFuente::whereKey($inc->id)->update(['usuarios_avisados_restablecimiento' => $n]);

            return $n;
        });
    }

    /** La fuente volvió a caer antes de poder avisar el restablecimiento: no se envía y queda registrado. */
    public function omitirRestablecimiento(IncidenteFuente $inc): void
    {
        $this->pendienteDeRestablecimiento($inc)->update(['restablecimiento_omitido' => true]);
    }

    /**
     * Usuarios activos que aceptaron su invitación: de organizaciones activas, más los de plataforma.
     *
     * @return Builder<User>
     */
    public function destinatarios(): Builder
    {
        return User::query()->activos()->whereNotNull('invitacion_aceptada_at')->where(function (Builder $q) {
            $q->where(fn (Builder $p) => $p->whereNull('organizacion_id')
                ->whereIn('rol', [Rol::Superadmin->value, Rol::FinanzasPlataforma->value]))
                ->orWhereHas('organizacion', fn (Builder $o) => $o->where('estado', EstadoOrganizacion::Activa->value));
        });
    }

    /** @return Builder<IncidenteFuente> */
    private function pendienteDeRestablecimiento(IncidenteFuente $inc): Builder
    {
        return IncidenteFuente::whereKey($inc->id)
            ->whereNotNull('fin_at')
            ->whereNotNull('aviso_caida_at')
            ->whereNull('aviso_restablecimiento_at')
            ->where('restablecimiento_omitido', false);
    }

    /** @param  callable(): Aviso  $nuevo */
    private function enviar(callable $nuevo): int
    {
        $porMinuto = max(1, (int) config('fuentes.avisos.por_minuto', 50));
        $ahora = now();
        $libre = Cache::get(self::SIGUIENTE_LIBRE);
        $inicio = is_int($libre) && $libre > $ahora->getTimestamp() ? $ahora->copy()->setTimestamp($libre) : $ahora->copy();
        $tanda = 0;
        $total = 0;
        $this->destinatarios()->chunkById($porMinuto, function ($usuarios) use ($nuevo, $inicio, &$tanda, &$total) {
            Notification::send($usuarios, $nuevo()->delay($inicio->copy()->addMinutes($tanda)));
            $tanda++;
            $total += $usuarios->count();
        });
        if ($tanda > 0) {
            Cache::forever(self::SIGUIENTE_LIBRE, $inicio->copy()->addMinutes($tanda)->getTimestamp());
        }

        return $total;
    }
}
