<?php

namespace App\Recoleccion;

use App\Jobs\DescargarEstadoDespacho;
use App\Models\Caso;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Corrida de estados por juzgado (Plan 2c, Task 3). Para el día dado (de Bogotá):
 * - cada juzgado con casos seguidos y prefijo recibe un DescargarEstadoDespacho en la cola
 *   'estados' (también el sin formato vigente, para que una lectura buena lo limpie);
 * - los juzgados sin prefijo o sin formato vigente y los radicados sin despacho se revisan por
 *   radicado (lotes del planificador, CPNU y portal), sin duplicados.
 *
 * Solo búsquedas públicas con la frase exacta de PrefijoEstado::consulta(). No se programa aquí
 * (Task 5) ni se construye el worker de la cola prioritaria (Task 4).
 */
final class CorridaEstados
{
    public function __construct(private readonly DirectorioDespachos $directorio) {}

    /**
     * @param  CarbonInterface  $dia  día de Bogotá (se usa su fecha)
     * @param  bool  $enLinea  corre cada trabajo aquí mismo (uso manual): el resumen sale completo
     */
    public function ejecutar(CarbonInterface $dia, bool $enLinea = false): ResumenCorrida
    {
        $fecha = $dia->format('Y-m-d');
        $resumen = new ResumenCorrida((string) Str::uuid(), $fecha);
        $porDespacho = null;
        $porRadicado = [];
        $trabajos = [];

        foreach ($this->directorio->pendientes() as $d) {
            if ($d->tienePrefijo()) {
                // También el sin formato: se sigue buscando su estado (una lectura buena lo limpia).
                $trabajos[] = new DescargarEstadoDespacho((int) $d->portal->id, $fecha, $resumen->corridaId);
                if (! $d->portal->sinFormatoVigente()) {
                    continue;
                }
                $resumen->sinFormato++;
            } else {
                $resumen->sinPrefijo++;
            }
            $porDespacho ??= $this->directorio->casosPorDespacho();
            array_push($porRadicado, ...($porDespacho[$d->despacho_nombre] ?? []));
        }

        $bases = $this->directorio->radicadosSinDespacho()->map(fn (string $r) => substr($r, 0, 21))->unique()->values();
        if ($bases->isNotEmpty()) {
            array_push($porRadicado, ...Caso::whereIn('radicado_base', $bases)->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        $resumen->porRadicado = count(ColasEstados::porRadicado($porRadicado));
        $resumen->juzgados = count($trabajos);
        // Antes de encolar: la página la ve aunque sus trabajos aún no terminen.
        $resumen->registrar();

        foreach ($trabajos as $t) {
            if (! $enLinea) {
                dispatch($t);

                continue;
            }
            try {
                dispatch_sync($t);
            } catch (Throwable $e) {
                report($e);
                Log::warning('Corrida de estados: un juzgado falló.', ['despacho_portal_id' => $t->despachoPortalId]);
                ResumenCorrida::sumar($resumen->corridaId, 'fallidos');
            }
        }

        return $resumen->conTrabajos();
    }
}
