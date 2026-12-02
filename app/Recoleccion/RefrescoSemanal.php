<?php

namespace App\Recoleccion;

use App\Models\Instancia;
use Carbon\CarbonInterface;

/**
 * Refresco semanal completo de una instancia en la revisión ligera (Plan 2c, Task 11): detalle,
 * sujetos y TODAS las actuaciones (no solo hasta la última conocida), para ver los autos que CPNU
 * registra tarde con una fecha vieja (no cambian fechaUltimaActuacion).
 *
 * Repartido en la semana por id: a cada instancia le toca el día (de Bogotá) id módulo 7, si no se
 * refrescó en las últimas HORAS_MINIMAS. Una sin refresco previo espera su día (no todas el día del
 * despliegue), salvo que se haya creado hace más de DIAS_ATRASO días. Una atrasada más de
 * DIAS_ATRASO (p. ej. su caso no se revisó su día) se refresca en la siguiente revisión y vuelve a
 * su día la semana siguiente; con déficit de capacidad, la confirmación pone primero esos casos.
 */
final class RefrescoSemanal
{
    public const HORAS_MINIMAS = 20;

    public const DIAS_ATRASO = 8;

    public static function toca(Instancia $instancia, ?CarbonInterface $momento = null): bool
    {
        $m = $momento ?? now();
        if (self::vencido($instancia, $m)) {
            return true;
        }
        $ultimo = $instancia->refresco_completo_at;
        $dia = $m->copy()->setTimezone((string) config('app.display_timezone', 'America/Bogota'))->dayOfWeek;
        if ((int) $instancia->id % 7 !== $dia) {
            return false;
        }

        return $ultimo === null || $ultimo->lt($m->copy()->subHours(self::HORAS_MINIMAS));
    }

    /**
     * Refresco atrasado: el último hace más de DIAS_ATRASO días o, si nunca lo tuvo, la instancia se
     * creó hace más de DIAS_ATRASO días (la puesta al día no se salta las que nunca se refrescaron).
     */
    public static function vencido(Instancia $instancia, ?CarbonInterface $momento = null): bool
    {
        $limite = ($momento ?? now())->copy()->subDays(self::DIAS_ATRASO);
        $ultimo = $instancia->refresco_completo_at;
        if ($ultimo !== null) {
            return $ultimo->lt($limite);
        }

        return $instancia->created_at !== null && $instancia->created_at->lt($limite);
    }

    /**
     * De $casoIds, los que tienen alguna instancia de CPNU (no privada) con el refresco vencido
     * (misma regla que vencido(), en SQL): la confirmación los pone primero.
     *
     * @param  list<int>  $casoIds
     * @return list<int>
     */
    public static function casosVencidos(array $casoIds): array
    {
        $limite = now()->subDays(self::DIAS_ATRASO);
        $out = [];
        foreach (array_chunk($casoIds, 500) as $parte) {
            array_push($out, ...Instancia::query()->toBase()->whereIn('caso_id', $parte)
                ->whereNotNull('cpnu_id_proceso')->where(fn ($q) => $q->where('es_privado', false)->orWhereNull('es_privado'))
                ->where(fn ($q) => $q->where('refresco_completo_at', '<', $limite)
                    ->orWhere(fn ($n) => $n->whereNull('refresco_completo_at')->where('created_at', '<', $limite)))
                ->distinct()->pluck('caso_id')->map(fn ($id) => (int) $id)->all());
        }

        return $out;
    }
}
