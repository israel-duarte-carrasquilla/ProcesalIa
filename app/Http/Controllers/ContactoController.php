<?php

namespace App\Http\Controllers;

use App\Mail\NuevaSolicitudContacto;
use App\Models\SolicitudContacto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ContactoController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'empresa' => ['required', 'string', 'max:255'],
            'correo' => ['required', 'string', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'casos_aproximados' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'mensaje' => ['nullable', 'string', 'max:2000'],
            'acepta_tratamiento' => ['accepted'],
            'sitio_web' => ['nullable', 'string', 'max:255'],
        ], [
            'acepta_tratamiento.accepted' => 'Debes aceptar la política de tratamiento de datos.',
        ]);

        $exito = redirect()->to(route('inicio').'/#contacto')
            ->with('contacto_ok', 'Gracias, te contactaremos pronto.');

        // Honeypot: un humano no ve este campo. Se finge éxito y no se guarda nada.
        if (filled($datos['sitio_web'] ?? null)) {
            return $exito;
        }

        $solicitud = SolicitudContacto::create([
            ...collect($datos)->only(['nombre', 'empresa', 'correo', 'telefono', 'casos_aproximados', 'mensaje'])->all(),
            'ip' => $request->ip(),
            'correo_enviado' => false,
        ]);

        // Se envía después de responder: el visitante no espera al SMTP ni depende de un worker.
        app()->terminating(function () use ($solicitud) {
            try {
                Mail::to(config('procesalia.correo_cotizaciones'))->send(new NuevaSolicitudContacto($solicitud));
                $solicitud->update(['correo_enviado' => true]);
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $exito;
    }
}
