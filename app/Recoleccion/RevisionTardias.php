<?php

namespace App\Recoleccion;

use App\Models\Instancia;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Actuaciones registradas tarde (decisión del dueño 2026-12-02/03). CPNU ordena las actuaciones por
 * fecha de la actuación: una registrada tarde con fecha vieja no cambia fechaUltimaActuacion y queda
 * debajo de la última conocida, así que la revisión ligera no la ve. De noche (01-05 de Bogotá),
 * ConfirmacionContinua usa la capacidad libre de cada hora en lotes de revisión ligera con los casos
 * que tienen alguna instancia de turno: esas instancias leen su página de actuaciones (ConsultaCpnu toma también
 * las que vienen debajo de la última conocida en esa página). A cada instancia le toca cada
 * fuentes.recoleccion.dias_revision_tardias días (3), repartidas por id. El refresco semanal
 * completo (RefrescoSemanal) sigue de respaldo para las que caen en páginas siguientes.
 */
final class RevisionTardias
{
    public const PREFIJO_LEIDO = 'revision-tardias:leido:';

    public const PREFIJO_CURSOR = 'revision-tardias:cursor:';

    public static function cadaDias(): int
    {
        return max(1, (int) config('fuentes.recoleccion.dias_revision_tardias', 3));
    }

    /** Turno del día (de Bogotá): días desde 1970-01-01 módulo cadaDias(). */
    public static function turno(?CarbonInterface $momento = null): int
    {
        $fecha = Carbon::instance($momento ?? now())->setTimezone((string) config('app.display_timezone', 'America/Bogota'))->toDateString();

        return intdiv(Carbon::parse($fecha, 'UTC')->getTimestamp(), 86400) % self::cadaDias();
    }

    public static function toca(Instancia $instancia, ?CarbonInterface $momento = null): bool
    {
        return (int) $instancia->id % self::cadaDias() === self::turno($momento);
    }

    /**
     * De $casoIds, los que tienen alguna instancia de CPNU no privada (es_privado = false, como la
     * revisión ligera; con null no leería nada) de turno hoy.
     *
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    public static function casosDeTurno(array $casoIds, ?CarbonInterface $momento = null): array
    {
        $out = [];
        foreach (array_chunk($casoIds, 500) as $parte) {
            array_push($out, ...Instancia::query()->toBase()->whereIn('caso_id', $parte)
                ->whereNotNull('cpnu_id_proceso')->where('es_privado', false)
                ->whereRaw('(id % ?) = ?', [self::cadaDias(), self::turno($momento)])
                ->distinct()->pluck('caso_id')->map(fn ($id) => (int) $id)->all());
        }
        sort($out);

        return $out;
    }

    /** Clave del caso para la noche de hoy (fecha de Bogotá). */
    private static function claveLeido(int $casoId): string
    {
        $dia = now()->setTimezone((string) config('app.display_timezone', 'America/Bogota'))->toDateString();

        return self::PREFIJO_LEIDO."{$dia}:{$casoId}";
    }

    /**
     * De $casoIds, los que aún no se encolaron esta noche (una consulta de caché por bloque).
     *
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    public static function sinLeerHoy(array $casoIds): array
    {
        $out = [];
        foreach (array_chunk($casoIds, 500) as $parte) {
            $vals = Cache::many(array_map(fn (int $id) => self::claveLeido($id), $parte));
            foreach ($parte as $id) {
                if (($vals[self::claveLeido($id)] ?? null) === null) {
                    $out[] = $id;
                }
            }
        }

        return $out;
    }

    /**
     * Rueda: primero los casos de id mayor que el último leído en el turno anterior de este grupo,
     * después los demás. Si la capacidad no alcanza para todo el grupo, la noche siguiente del turno
     * sigue donde quedó (no se leen siempre los mismos).
     *
     * @param  list<int>  $casoIds  ordenados por id
     * @return list<int>
     */
    public static function enRueda(array $casoIds): array
    {
        $cursor = (int) Cache::get(self::PREFIJO_CURSOR.self::turno(), 0);
        $despues = array_values(array_filter($casoIds, fn (int $id) => $id > $cursor));

        return [...$despues, ...array_values(array_filter($casoIds, fn (int $id) => $id <= $cursor))];
    }

    /** Último caso leído con la capacidad libre en este turno: la próxima noche del turno sigue después. */
    public static function avanzarRueda(int $casoId): void
    {
        Cache::forever(self::PREFIJO_CURSOR.self::turno(), $casoId);
    }

    public static function marcarLeido(int $casoId): void
    {
        Cache::put(self::claveLeido($casoId), 1, now()->addDays(2));
    }
}
