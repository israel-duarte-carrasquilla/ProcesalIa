<?php

namespace App\Notifications;

use App\Recoleccion\MonitorDisponibilidad;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aviso a todos los usuarios activos: una fuente de la Rama Judicial no responde. Sin datos de casos. */
class FuenteCaida extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $fuente, public readonly CarbonInterface $inicio) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $nombre = MonitorDisponibilidad::nombre($this->fuente);

        return (new MailMessage)
            ->subject("La {$nombre} de la Rama Judicial no responde")
            ->greeting('Hola '.$notifiable->name)
            ->line("La {$nombre} de la Rama Judicial no responde desde ".self::momento($this->inicio).' (hora de Bogotá).')
            ->line('Es una falla del servicio de la Rama Judicial, no de ProcesalIA.')
            ->line('ProcesalIA sigue verificando cada minuto y, cuando el servicio vuelva, se pondrá al día automáticamente. No tiene que hacer nada.')
            ->salutation('ProcesalIA');
    }

    /** "las 10:42 del 25/11/2026", en la zona de presentación. */
    public static function momento(CarbonInterface $t): string
    {
        $local = $t->copy()->setTimezone(config('app.display_timezone', 'America/Bogota'));

        return 'las '.$local->format('H:i').' del '.$local->format('d/m/Y');
    }
}
