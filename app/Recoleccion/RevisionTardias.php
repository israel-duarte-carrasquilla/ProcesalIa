<?php

namespace App\Recoleccion;

use App\Jobs\RecolectarLote;
use App\Models\Instancia;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Actuaciones registradas tarde (decisión del dueño 2026-12-02/03). CPNU ordena las actuaciones por
 * fecha de la actuación: una registrada tarde con fecha vieja no cambia fechaUltimaActuacion y queda
 * debajo de la última conocida, así que la revisión ligera no la ve. Cada noche, desde la 01:00 de
 * Bogotá (procesalia:revisar-tardias), se encola un lote de revisión ligera con los casos que tienen
 * alguna instancia de turno: esas instancias leen su página de actuaciones (ConsultaCpnu toma también
 * las que vienen debajo de la última conocida en esa página). A cada instancia le toca cada
 * fuentes.recoleccion.dias_revision_tardias días (3), repartidas por id. El refresco semanal
 * completo (RefrescoSemanal) sigue de respaldo para las que caen en páginas siguientes.
 */
final class RevisionTardias
{
    public const CLAVE_RESULTADO = 'revision-tardias:resultado';

    public function __construct(private readonly PlanificadorRecoleccion $planificador) {}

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

    /**
     * Encola los lotes de la noche (cola de recolección, canal de CPNU). Un caso aún pendiente de
     * una noche anterior no se vuelve a encolar.
     *
     * @return array{casos: int, de_turno: int, encolados: int, turno: int, cada_dias: int}
     */
    public function despachar(): array
    {
        $ids = $this->planificador->casosConSeguimientoActivo();
        $deTurno = self::casosDeTurno($ids);
        $clave = fn (int $id) => RecolectarLote::clavePendiente(RecolectarLote::TARDIAS, $id);
        $elegidos = array_values(array_filter($deTurno, fn (int $id) => ! Cache::has($clave($id))));
        foreach (array_chunk($elegidos, max(1, (int) config('fuentes.recoleccion.lote', 10))) as $lote) {
            $pendiente = dispatch((new RecolectarLote($lote, ['cpnu']))->para(RecolectarLote::TARDIAS));
            unset($pendiente); // encola aquí, antes de poner las claves
            foreach ($lote as $id) {
                Cache::put($clave($id), 1, now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1));
            }
        }
        $res = ['casos' => count($ids), 'de_turno' => count($deTurno), 'encolados' => count($elegidos), 'turno' => self::turno(), 'cada_dias' => self::cadaDias()];
        Cache::forever(self::CLAVE_RESULTADO, ['despachado_at' => now()->toIso8601String(), ...$res]);

        return $res;
    }
}
