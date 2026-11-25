<?php

namespace App\Notifications;

use App\Recoleccion\MonitorDisponibilidad;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aviso: la fuente volvió a responder (solo si antes se avisó la caída). Sin datos de casos. */
class FuenteRestablecida extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $fuente,
        public readonly CarbonInterface $inicio,
        public readonly int $duracionSegundos,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $frase = MonitorDisponibilidad::sujeto($this->fuente).' de la Rama Judicial '
            .MonitorDisponibilidad::verbo($this->fuente, 'volvió a responder', 'volvieron a responder');
        $estuvo = MonitorDisponibilidad::verbo($this->fuente, 'Estuvo', 'Estuvieron');

        return (new MailMessage)
            ->subject($frase)
            ->greeting('Hola '.$notifiable->name)
            ->line("{$frase}. {$estuvo} sin servicio desde "
                .FuenteCaida::momento($this->inicio).' (hora de Bogotá), durante '.self::duracion($this->duracionSegundos).'.')
            ->line('ProcesalIA ya consulta de nuevo y se pondrá al día automáticamente. No tiene que hacer nada.')
            ->salutation('ProcesalIA');
    }

    /** "45 min", "2 h", "1 h 25 min" (mínimo 1 min). */
    public static function duracion(int $segundos): string
    {
        $minutos = max(1, intdiv($segundos, 60));
        [$h, $m] = [intdiv($minutos, 60), $minutos % 60];
        if ($h === 0) {
            return "{$m} min";
        }

        return $m === 0 ? "{$h} h" : "{$h} h {$m} min";
    }
}
