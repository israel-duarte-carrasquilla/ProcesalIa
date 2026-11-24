<?php

namespace App\Enums;

enum EstadoOrganizacion: string
{
    case PendienteAprobacion = 'pendiente_aprobacion';
    case Activa = 'activa';
    case Suspendida = 'suspendida';
    case Rechazada = 'rechazada';
}
