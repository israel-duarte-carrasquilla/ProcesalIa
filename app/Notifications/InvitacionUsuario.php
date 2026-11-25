<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvitacionUsuario extends Notification
{
    public function __construct(public readonly string $token, public readonly string $nombreOrganizacion) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
            'invitacion' => 1,
        ], false));

        return (new MailMessage)
            ->subject('Te invitaron a ProcesalIA')
            ->greeting('Hola '.$notifiable->name)
            ->line("Te invitaron a ProcesalIA como parte de {$this->nombreOrganizacion}.")
            ->line('Define tu contraseña para empezar a usar la plataforma.')
            ->action('Definir mi contraseña', $url)
            ->line('Este enlace vence en 7 días. Si vence, pide a tu administrador que te reenvíe la invitación.')
            ->line('Si no esperabas esta invitación, ignora este correo.')
            ->salutation('ProcesalIA');
    }
}
