<?php

namespace App\Recoleccion;

use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Disponibilidad de las fuentes de la Rama Judicial (decisiones del dueño 2026-11-25).
 *
 * - Solo las sondas de procesalia:verificar-fuentes llaman a registrar(); las revisiones de la
 *   recolección nunca abren ni cierran incidentes.
 * - Caída confirmada con N fallos seguidos (5): el incidente empieza en el primer fallo.
 * - Restablecimiento con M éxitos seguidos (2): el incidente termina en el primer éxito.
 * - Si la última verificación tiene más de RACHA_VIEJA_SEGUNDOS, las rachas se reinician: un
 *   primer fallo viejo nunca es el inicio de un incidente.
 * - Al cerrar se encola una recolección completa de esa fuente (con antirrebote de 30 min),
 *   solo si la recolección está activa (fuentes.recoleccion.activa).
 * - Con fuentes.avisos.activos apagado se sigue sondeando y abriendo/cerrando incidentes, pero
 *   procesarAvisos() no envía ni marca nada.
 * - Avisos (procesarAvisos, cada minuto): solo dentro de HorarioComunicaciones. Primero los
 *   restablecimientos pendientes y luego las caídas. La caída se avisa mientras el incidente
 *   siga abierto; el restablecimiento solo si se avisó la caída, y se omite si la fuente ya
 *   volvió a caer (queda restablecimiento_omitido).
 * - Errores internos de la sonda se cuentan aparte; nunca abren incidentes.
 */
class MonitorDisponibilidad
{
    public const FUENTES = ['cpnu', 'portal'];

    /** fuente => [artículo, nombre, plural] */
    public const NOMBRES = [
        'cpnu' => ['La', 'Consulta de Procesos', false],
        'portal' => ['Las', 'Publicaciones Procesales', true],
    ];

    public const RACHA_VIEJA_SEGUNDOS = 180;

    public const ERRORES_INTERNOS_CRITICOS = 10;

    public function __construct(
        private readonly HorarioComunicaciones $horario,
        private readonly AvisosIncidente $avisos,
        private readonly PlanificadorRecoleccion $planificador,
    ) {}

    public static function nombre(string $fuente): string
    {
        return self::NOMBRES[$fuente][1] ?? $fuente;
    }

    /** "La Consulta de Procesos" / "Las Publicaciones Procesales". */
    public static function sujeto(string $fuente): string
    {
        return isset(self::NOMBRES[$fuente]) ? self::NOMBRES[$fuente][0].' '.self::NOMBRES[$fuente][1] : $fuente;
    }

    /** Conjuga según la fuente: verbo('cpnu', 'responde', 'responden'). */
    public static function verbo(string $fuente, string $singular, string $plural): string
    {
        return (self::NOMBRES[$fuente][2] ?? false) ? $plural : $singular;
    }

    /** Resultado de una sonda: $error null = la fuente respondió. */
    public function registrar(string $fuente, ?string $error, ?int $httpStatus = null): void
    {
        $ahora = now();
        $cambio = DB::transaction(function () use ($fuente, $error, $httpStatus, $ahora) {
            $estado = EstadoFuente::query()->lockForUpdate()->firstOrCreate(['fuente' => $fuente]);
            $this->reiniciarSiVieja($estado, $ahora);
            $estado->errores_internos_consecutivos = 0;

            return $error === null ? $this->exito($estado, $ahora) : $this->fallo($estado, $error, $httpStatus, $ahora);
        });

        if ($cambio !== null) {
            IncidenteFuente::olvidarFranja();
        }
        if ($cambio === 'cerro' && (bool) config('fuentes.recoleccion.activa', false)) {
            $this->planificador->despacharRecuperacion($fuente);
        }
    }

    /** Falla nuestra en la sonda (no de la fuente): se cuenta y, al llegar al tope, un log crítico. */
    public function registrarErrorInterno(string $fuente, Throwable $e): void
    {
        $n = DB::transaction(function () use ($fuente) {
            $estado = EstadoFuente::query()->lockForUpdate()->firstOrCreate(['fuente' => $fuente]);
            $estado->errores_internos_consecutivos = (int) $estado->errores_internos_consecutivos + 1;
            $estado->save();

            return $estado->errores_internos_consecutivos;
        });
        if ($n === self::ERRORES_INTERNOS_CRITICOS) {
            Log::critical("La sonda de {$fuente} lleva {$n} errores internos seguidos (no es caída de la fuente).", [
                'error' => $e::class.': '.Str::limit($e->getMessage(), 300),
            ]);
        }
    }

    public function procesarAvisos(): void
    {
        // Avisos apagados: no se envía ni se marca nada. Al encenderlos, un incidente aún abierto
        // se avisa con las reglas normales; uno ya cerrado nunca (su caída no quedó avisada).
        if (! (bool) config('fuentes.avisos.activos', false)) {
            return;
        }
        if (! $this->horario->permitido(now())) {
            return;
        }
        $restablecidos = IncidenteFuente::whereNotNull('fin_at')
            ->whereNotNull('aviso_caida_at')
            ->whereNull('aviso_restablecimiento_at')
            ->where('restablecimiento_omitido', false)
            ->orderBy('id')
            ->get();
        foreach ($restablecidos as $inc) {
            $volvioACaer = IncidenteFuente::where('fuente', $inc->fuente)->whereNull('fin_at')->where('id', '>', $inc->id)->exists();
            $volvioACaer ? $this->avisos->omitirRestablecimiento($inc) : $this->avisos->restablecimiento($inc);
        }
        foreach (IncidenteFuente::whereNull('fin_at')->whereNull('aviso_caida_at')->orderBy('id')->get() as $inc) {
            $this->avisos->caida($inc);
        }
    }

    private function reiniciarSiVieja(EstadoFuente $estado, CarbonInterface $ahora): void
    {
        $ultima = collect([$estado->ultimo_ok_at, $estado->ultimo_fallo_at])->filter()->max();
        if ($ultima !== null && $ahora->getTimestamp() - $ultima->getTimestamp() > self::RACHA_VIEJA_SEGUNDOS) {
            $estado->fill([
                'fallos_consecutivos' => 0,
                'exitos_consecutivos' => 0,
                'primer_fallo_at' => null,
                'primer_exito_at' => null,
            ]);
        }
    }

    /** @return 'abrio'|null */
    private function fallo(EstadoFuente $estado, string $error, ?int $httpStatus, CarbonInterface $ahora): ?string
    {
        $cambio = null;
        $error = Str::limit($error, 500, '');
        $estado->fill([
            'fallos_consecutivos' => (int) $estado->fallos_consecutivos + 1,
            'exitos_consecutivos' => 0,
            'primer_exito_at' => null,
            'primer_fallo_at' => $estado->primer_fallo_at ?? $ahora,
            'ultimo_fallo_at' => $ahora,
            'ultimo_error' => $error,
        ]);

        if ($estado->incidente_abierto_id !== null) {
            IncidenteFuente::whereKey($estado->incidente_abierto_id)->update(['ultimo_error' => $error, 'ultimo_http_status' => $httpStatus]);
        } elseif ($estado->fallos_consecutivos >= (int) config('fuentes.monitor.fallos_para_caida', 5)) {
            $inc = IncidenteFuente::create([
                'fuente' => $estado->fuente,
                'inicio_at' => $estado->primer_fallo_at,
                'ultimo_error' => $error,
                'ultimo_http_status' => $httpStatus,
            ]);
            $estado->incidente_abierto_id = $inc->id;
            $cambio = 'abrio';
        }
        $estado->save();

        return $cambio;
    }

    /** @return 'cerro'|null */
    private function exito(EstadoFuente $estado, CarbonInterface $ahora): ?string
    {
        $estado->fill([
            'exitos_consecutivos' => (int) $estado->exitos_consecutivos + 1,
            'fallos_consecutivos' => 0,
            'primer_fallo_at' => null,
            'primer_exito_at' => $estado->primer_exito_at ?? $ahora,
            'ultimo_ok_at' => $ahora,
        ]);

        $cambio = null;
        if ($estado->incidente_abierto_id !== null
            && $estado->exitos_consecutivos >= (int) config('fuentes.monitor.exitos_para_restablecer', 2)) {
            $inc = IncidenteFuente::find($estado->incidente_abierto_id);
            if ($inc !== null) {
                $fin = $estado->primer_exito_at;
                $inc->update([
                    'fin_at' => $fin,
                    'duracion_segundos' => max(0, $fin->getTimestamp() - $inc->inicio_at->getTimestamp()),
                ]);
            }
            $estado->incidente_abierto_id = null;
            $cambio = 'cerro';
        }
        $estado->save();

        return $cambio;
    }
}
