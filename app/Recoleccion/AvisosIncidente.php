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
use Illuminate\Support\Facades\Notification;

/**
 * Envía los avisos de caída y restablecimiento a todos los usuarios activos, por la cola y en
 * tandas de config('fuentes.avisos.por_minuto') (la tanda i sale i minutos después).
 * Cada aviso se marca en el incidente con un UPDATE condicional antes de encolar: sale una vez.
 * Quién decide CUÁNDO se avisa es MonitorDisponibilidad.
 */
class AvisosIncidente
{
    public function caida(IncidenteFuente $inc): int
    {
        if (IncidenteFuente::whereKey($inc->id)->whereNull('aviso_caida_at')->update(['aviso_caida_at' => now()]) !== 1) {
            return 0;
        }
        $n = $this->enviar(fn () => new FuenteCaida($inc->fuente, $inc->inicio_at));
        IncidenteFuente::whereKey($inc->id)->update(['usuarios_avisados' => $n]);

        return $n;
    }

    public function restablecimiento(IncidenteFuente $inc): int
    {
        $marcado = IncidenteFuente::whereKey($inc->id)
            ->whereNotNull('aviso_caida_at')
            ->whereNull('aviso_restablecimiento_at')
            ->update(['aviso_restablecimiento_at' => now()]);
        if ($marcado !== 1) {
            return 0;
        }
        $n = $this->enviar(fn () => new FuenteRestablecida($inc->fuente, $inc->inicio_at, (int) $inc->duracion_segundos));
        IncidenteFuente::whereKey($inc->id)->update(['usuarios_avisados' => max($n, (int) $inc->usuarios_avisados)]);

        return $n;
    }

    /**
     * Usuarios activos (no desactivados) de organizaciones activas, más los de plataforma.
     *
     * @return Builder<User>
     */
    public function destinatarios(): Builder
    {
        return User::query()->activos()->where(function (Builder $q) {
            $q->where(fn (Builder $p) => $p->whereNull('organizacion_id')
                ->whereIn('rol', [Rol::Superadmin->value, Rol::FinanzasPlataforma->value]))
                ->orWhereHas('organizacion', fn (Builder $o) => $o->where('estado', EstadoOrganizacion::Activa->value));
        });
    }

    /** @param  callable(): Aviso  $nuevo */
    private function enviar(callable $nuevo): int
    {
        $porMinuto = max(1, (int) config('fuentes.avisos.por_minuto', 50));
        $base = now();
        $tanda = 0;
        $total = 0;
        $this->destinatarios()->chunkById($porMinuto, function ($usuarios) use ($nuevo, $base, &$tanda, &$total) {
            Notification::send($usuarios, $nuevo()->delay($base->copy()->addMinutes($tanda)));
            $tanda++;
            $total += $usuarios->count();
        });

        return $total;
    }
}
