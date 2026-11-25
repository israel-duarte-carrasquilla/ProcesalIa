<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/** Caída confirmada de una fuente de la Rama Judicial (la abre y cierra MonitorDisponibilidad). */
class IncidenteFuente extends Model
{
    public const CACHE_ABIERTOS = 'incidentes-fuente-abiertos';

    protected $table = 'incidentes_fuente';

    protected $fillable = [
        'fuente',
        'inicio_at',
        'fin_at',
        'duracion_segundos',
        'ultimo_error',
        'aviso_caida_at',
        'aviso_restablecimiento_at',
        'usuarios_avisados',
        'ultimo_http_status',
        'usuarios_avisados_restablecimiento',
        'restablecimiento_omitido',
    ];

    protected function casts(): array
    {
        return [
            'inicio_at' => 'datetime',
            'fin_at' => 'datetime',
            'aviso_caida_at' => 'datetime',
            'aviso_restablecimiento_at' => 'datetime',
            'duracion_segundos' => 'integer',
            'usuarios_avisados' => 'integer',
            'ultimo_http_status' => 'integer',
            'usuarios_avisados_restablecimiento' => 'integer',
            'restablecimiento_omitido' => 'boolean',
        ];
    }

    public function estaAbierto(): bool
    {
        return $this->fin_at === null;
    }

    /** @return list<string> fuentes con un incidente abierto (consulta fresca, sin caché) */
    public static function fuentesCaidas(): array
    {
        return static::query()->whereNull('fin_at')->distinct()->pluck('fuente')->all();
    }

    /**
     * Incidentes abiertos para la franja del panel: una consulta indexada, en caché 60 s
     * (el monitor la invalida al abrir o cerrar un incidente).
     *
     * @return list<array{fuente: string, inicio_at: string}>
     */
    public static function abiertosParaFranja(): array
    {
        return Cache::remember(self::CACHE_ABIERTOS, 60, fn () => static::query()
            ->whereNull('fin_at')
            ->orderBy('inicio_at')
            ->get(['fuente', 'inicio_at'])
            ->map(fn (self $i) => ['fuente' => $i->fuente, 'inicio_at' => $i->inicio_at->toIso8601String()])
            ->all());
    }

    public static function olvidarFranja(): void
    {
        Cache::forget(self::CACHE_ABIERTOS);
    }
}
