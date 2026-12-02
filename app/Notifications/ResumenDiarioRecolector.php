<?php

namespace App\Notifications;

use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\EstadosDelDia;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Resumen diario del recolector a los superadministradores (ResumenDiario). Solo conteos: nunca
 * radicados, casos ni nombres de juzgados. Cada problema dice qué hacer.
 */
class ResumenDiarioRecolector extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $datos */
    public function __construct(public readonly string $dia, public readonly array $datos) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$lineas, $problemas] = $this->lineas();
        $fecha = Carbon::createFromFormat('Y-m-d', $this->dia)->format('d/m/Y');
        $m = (new MailMessage)
            ->subject("ProcesalIA: resumen del recolector del {$fecha}".($problemas ? ' (requiere atención)' : ''))
            ->greeting('Hola '.$notifiable->name);
        foreach ($lineas as $l) {
            $m->line($l);
        }

        return $m->line('Detalle en /plataforma/recolector y en docs/runbook.md §8.3.')->salutation('ProcesalIA');
    }

    /** @return array{0: list<string>, 1: bool} líneas y si hay algún problema */
    public function lineas(): array
    {
        $l = [];
        $problemas = false;
        $v = $this->datos['verificacion'] ?? null;
        if (is_array($v)) {
            $cubiertos = (int) $v['cubiertos_por_estado'] + (int) $v['cubiertos_por_radicado'];
            $l[] = "Casos revisados entre las {$v['ventana_desde']} y las {$v['ventana_hasta']}: {$cubiertos} de {$v['casos']} (por estado: {$v['cubiertos_por_estado']}; por radicado: {$v['cubiertos_por_radicado']}).";
            if ((int) $v['sin_revisar'] > 0) {
                $problemas = true;
                $l[] = "Faltan {$v['sin_revisar']} casos sin revisar en la ventana. Qué hacer: revise /plataforma/recolector y el log (critical); si CPNU o el portal estuvieron caídos, los lotes de seguimiento los completan; si se repite, aumente la capacidad.";
            }
            $j = (array) $v['juzgados'];
            $l[] = 'Juzgados: Estado leído: '.(int) ($j[EstadosDelDia::LEIDO] ?? 0).'; Sin estado: '.(int) ($j[EstadosDelDia::SIN_ESTADO] ?? 0)
                .'; Sin formato: '.(int) ($j[EstadosDelDia::SIN_FORMATO] ?? 0).'; Sin prefijo: '.(int) ($j[BarridoMatutino::SIN_PREFIJO] ?? 0)
                .'; Sin prefijo posible: '.(int) ($j[BarridoMatutino::SIN_PREFIJO_POSIBLE] ?? 0)
                .'; Prefijo sin resultados: '.(int) ($j[EstadosDelDia::PREFIJO_VIEJO] ?? 0).'; Fallidos: '.(int) ($j[EstadosDelDia::FALLIDO] ?? 0)
                .'; Sin consultar: '.(int) ($j[BarridoMatutino::SIN_CONSULTAR] ?? 0).'.';
            if ((int) ($j[EstadosDelDia::SIN_FORMATO] ?? 0) > 0) {
                $problemas = true;
                $l[] = 'Hay juzgados sin formato: sus casos se revisan por radicado. Qué hacer: si sigue más de una semana, revise el estado de esos juzgados en el portal.';
            }
            if ((int) ($j[BarridoMatutino::SIN_PREFIJO] ?? 0) + (int) ($j[EstadosDelDia::PREFIJO_VIEJO] ?? 0) > 0) {
                $problemas = true;
                $l[] = 'Hay juzgados sin prefijo o con prefijo sin resultados: sus casos se revisan por radicado (más lento). Qué hacer: ejecute procesalia:aprender-despachos o registre el prefijo a mano.';
            }
            if ((int) ($j[EstadosDelDia::FALLIDO] ?? 0) + (int) ($j[BarridoMatutino::SIN_CONSULTAR] ?? 0) > 0) {
                $problemas = true;
                $l[] = 'Hay juzgados cuyo estado falló o no se consultó. Qué hacer: revise los incidentes del portal y que los crons procesalia-schedule y procesalia-estados estén corriendo.';
            }
        } elseif (! ($this->datos['habil'] ?? true)) {
            $l[] = 'Día no hábil: no hay verificación de las 09:50; corrieron la corrida de estados de las 09:00 y la verificación 1 a 1 de todos los casos.';
        } else {
            $problemas = true;
            $l[] = 'No hay verificación de las 09:50 de este día. Qué hacer: revise que RECOLECCION_ACTIVA esté encendido y que el cron procesalia-schedule esté corriendo.';
        }

        $deficit = (int) ($this->datos['deficit'] ?? 0);
        if ($deficit > 0) {
            $problemas = true;
            $l[] = "Capacidad insuficiente: faltan hasta {$deficit} casos por hora para revisar todos los casos cada día. Qué hacer: revise la pausa de CPNU (CPNU_PAUSA_MIN_MS) y los segundos por caso en /plataforma/recolector (runbook §8.3).";
        } else {
            $l[] = 'Capacidad de confirmación: suficiente.';
        }

        $cob = $this->datos['cobertura'] ?? null;
        if (is_array($cob)) {
            $pct = rtrim(rtrim(number_format((float) $cob['porcentaje'], 1, ',', ''), '0'), ',');
            $l[] = "Casos revisados en CPNU en las últimas 24 h: {$cob['revisados']} de {$cob['casos']} ({$pct} %).";
            if ((int) $cob['deficit'] > 0) {
                $problemas = true;
                $l[] = "Faltan {$cob['deficit']} casos por revisar en las últimas 24 h (meta: todos). Qué hacer: revise el déficit de capacidad, el cron procesalia-recoleccion y los enfriamientos de CPNU (403/429) en el log.";
            }
        }
        if (isset($this->datos['pausa_ms'], $this->datos['capacidad_ritmo_dia'])) {
            $l[] = "Ritmo de CPNU: pausa actual {$this->datos['pausa_ms']} ms; capacidad estimada de la revisión ligera: {$this->datos['capacidad_ritmo_dia']} casos por día.";
        }

        $cargas = (int) ($this->datos['carga_inicial_pendientes'] ?? 0);
        if ($cargas > 0) {
            $l[] = "Casos con la carga inicial (historial) pendiente: {$cargas}. Qué hacer: nada si baja de un día a otro (corre un caso a la vez, cede a la prioritaria y a la confirmación y se pausa de 07:00 a 10:00); si no baja, revise el cron procesalia-carga-inicial y CARGA_INICIAL_ACTIVA (runbook §8.6).";
        }
        $fallidos = (int) ($this->datos['fallidos'] ?? 0);
        $l[] = "Trabajos fallidos desde el resumen anterior: {$fallidos}.";
        if ($fallidos > 0) {
            $problemas = true;
            $l[] = 'Qué hacer: revíselos con php artisan queue:failed (los casos de un lote fallido se reencolan solos; un fallo que se repite es un error a corregir).';
        }

        return [$l, $problemas];
    }
}
