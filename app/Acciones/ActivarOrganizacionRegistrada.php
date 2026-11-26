<?php

namespace App\Acciones;

use App\Dominio\Identificacion\IdentificacionInvalida;
use App\Dominio\Identificacion\NumeroIdentificacion;
use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\NuevaOrganizacionActiva;
use App\Support\Auditar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Activa sin aprobación manual una organización que se registró sola, cuando su administrador
 * ya confirmó el correo y la facturación mínima está completa y es válida (decisión del dueño,
 * 2026-11-26). Nunca toca organizaciones rechazadas, suspendidas o creadas por la plataforma.
 */
class ActivarOrganizacionRegistrada
{
    /** @return bool true si la organización quedó activa en esta llamada */
    public function intentar(User $admin): bool
    {
        if ($admin->rol !== Rol::AdminOrganizacion || ! $admin->estaActivo() || ! $admin->hasVerifiedEmail()
            || $admin->organizacion_id === null) {
            return false;
        }

        $org = DB::transaction(function () use ($admin) {
            $org = Organizacion::whereKey($admin->organizacion_id)->lockForUpdate()->first();
            if ($org === null || ! self::cumple($org)) {
                return null;
            }

            $org->forceFill(['estado' => EstadoOrganizacion::Activa, 'aprobada_at' => now()])->save();
            Auditar::registrar('organizacion.activada_automaticamente', $org,
                ['estado' => EstadoOrganizacion::PendienteAprobacion->value, 'aprobada_at' => null],
                ['estado' => EstadoOrganizacion::Activa->value, 'aprobada_at' => $org->aprobada_at->format('c')],
                $admin);

            return $org;
        });

        if ($org === null) {
            return false;
        }

        try {
            $superadmins = User::activos()->where('rol', Rol::Superadmin)->get();
            Notification::send($superadmins, new NuevaOrganizacionActiva($org, $admin));
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /** Solo el administrador de una organización registrada y pendiente completa su facturación. */
    public static function puedeCompletarFacturacion(?User $user): bool
    {
        $org = $user?->organizacion;

        return $user?->rol === Rol::AdminOrganizacion
            && $org !== null
            && $org->origen === 'registro'
            && $org->estado === EstadoOrganizacion::PendienteAprobacion;
    }

    /** Registrada sola, pendiente y con la facturación mínima completa y válida. */
    public static function cumple(Organizacion $org): bool
    {
        return $org->origen === 'registro'
            && $org->estado === EstadoOrganizacion::PendienteAprobacion
            && self::facturacionCompletaYValida($org);
    }

    public static function facturacionCompletaYValida(Organizacion $org): bool
    {
        if ($org->identificacionFacturacion() === null
            || filter_var($org->correo_facturacion, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            // Lo guardado debe estar ya normalizado: así se descartan datos viejos que no pasarían hoy.
            return NumeroIdentificacion::normalizar($org->tipo_identificacion, $org->numero_identificacion)
                === $org->numero_identificacion;
        } catch (IdentificacionInvalida) {
            return false;
        }
    }
}
