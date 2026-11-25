<?php

namespace App\Recoleccion;

use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Disponibilidad de las fuentes de la Rama Judicial (decisiones del dueño 2026-11-25).
 *
 * - Solo las sondas de procesalia:verificar-fuentes llaman a registrar(); las revisiones de la
 *   recolección nunca abren ni cierran incidentes.
 * - Caída confirmada con N fallos seguidos (5): el incidente empieza en el primer fallo.
 * - Restablecimiento con M éxitos seguidos (2): el incidente termina en el primer éxito.
 * - Al cerrar se encola una recolección completa de esa fuente.
 * - Avisos (procesarAvisos, cada minuto): solo dentro de HorarioComunicaciones. La caída se avisa
 *   en cuanto la ventana lo permita mientras el incidente siga abierto; el restablecimiento solo
 *   si se avisó la caída (si cierra fuera de horario, al abrir la ventana).
 */
class MonitorDisponibilidad
{
    public const FUENTES = ['cpnu', 'portal'];

    public const NOMBRES = [
        'cpnu' => 'Consulta de Procesos',
        'portal' => 'Publicaciones Procesales',
    ];

    public function __construct(
        private readonly HorarioComunicaciones $horario,
        private readonly AvisosIncidente $avisos,
        private readonly PlanificadorRecoleccion $planificador,
    ) {}

    public static function nombre(string $fuente): string
    {
        return self::NOMBRES[$fuente] ?? $fuente;
    }

    /** Resultado de una sonda: $error null = la fuente respondió. */
    public function registrar(string $fuente, ?string $error): void
    {
        $ahora = now();
        $cambio = DB::transaction(function () use ($fuente, $error, $ahora) {
            $estado = EstadoFuente::query()->lockForUpdate()->firstOrCreate(['fuente' => $fuente]);

            return $error === null ? $this->exito($estado, $ahora) : $this->fallo($estado, $error, $ahora);
        });

        if ($cambio !== null) {
            IncidenteFuente::olvidarFranja();
        }
        if ($cambio === 'cerro') {
            $this->planificador->despacharLotes([$fuente]);
        }
    }

    public function procesarAvisos(): void
    {
        if (! $this->horario->permitido(now())) {
            return;
        }
        foreach (IncidenteFuente::whereNull('fin_at')->whereNull('aviso_caida_at')->orderBy('id')->get() as $inc) {
            $this->avisos->caida($inc);
        }
        $restablecidos = IncidenteFuente::whereNotNull('fin_at')
            ->whereNotNull('aviso_caida_at')
            ->whereNull('aviso_restablecimiento_at')
            ->orderBy('id')
            ->get();
        foreach ($restablecidos as $inc) {
            $this->avisos->restablecimiento($inc);
        }
    }

    /** @return 'abrio'|null */
    private function fallo(EstadoFuente $estado, string $error, CarbonInterface $ahora): ?string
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
            IncidenteFuente::whereKey($estado->incidente_abierto_id)->update(['ultimo_error' => $error]);
        } elseif ($estado->fallos_consecutivos >= (int) config('fuentes.monitor.fallos_para_caida', 5)) {
            $inc = IncidenteFuente::create([
                'fuente' => $estado->fuente,
                'inicio_at' => $estado->primer_fallo_at,
                'ultimo_error' => $error,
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
