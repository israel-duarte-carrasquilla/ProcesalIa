<?php

namespace App\Mail;

use App\Models\SolicitudContacto;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class NuevaSolicitudContacto extends Mailable
{
    public function __construct(public readonly SolicitudContacto $solicitud) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Nueva solicitud de información: '.$this->limpiar($this->solicitud->empresa, 80),
            replyTo: [new Address($this->solicitud->correo, $this->limpiar($this->solicitud->nombre, 80))],
        );
    }

    /** Quita saltos de línea (inyección de cabeceras) y limita la longitud. */
    private function limpiar(string $texto, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\r\n]+/', ' ', $texto)), 0, $max);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.nueva-solicitud-contacto');
    }
}
