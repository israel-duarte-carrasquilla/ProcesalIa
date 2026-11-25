<?php

namespace App\Notifications;

use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NuevaEmpresaPendiente extends Notification
{
    public function __construct(public readonly Organizacion $organizacion, public readonly User $admin) {}

    /** Escapa caracteres con significado en Markdown (el cuerpo del correo se interpreta como tal). */
    private static function md(string $texto): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+!|<>~])/', '\\\\$1', $texto);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Nueva empresa pendiente de aprobación')
            ->greeting('Hola '.$notifiable->name)
            ->line('Se registró una nueva empresa: '.self::md($this->organizacion->nombre).'.')
            ->line('Administrador: '.self::md($this->admin->name).' ('.self::md($this->admin->email).').')
            ->action('Revisar organizaciones', url('/plataforma/organizaciones'))
            ->salutation('ProcesalIA');
    }
}
