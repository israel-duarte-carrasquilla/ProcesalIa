<?php

namespace App\Http\Controllers\Auth;

use App\Acciones\ActivarOrganizacionRegistrada;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegistroRequest;
use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\NuevaEmpresaPendiente;
use Illuminate\Support\Facades\Notification;
use Throwable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     */
    public function store(RegistroRequest $request): RedirectResponse
    {
        $organizacion = null;
        $user = DB::transaction(function () use ($request, &$organizacion) {
            $organizacion = Organizacion::create([
                'nombre' => $request->organizacion,
                'origen' => 'registro',
                'terminos_version_aceptada' => config('procesalia.terminos_version'),
                'terminos_aceptados_at' => now(),
                ...$request->facturacion(),
            ]);

            $user = new User([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
            ]);
            $user->rol = Rol::AdminOrganizacion;
            $user->organizacion_id = $organizacion->id;
            $user->invitacion_aceptada_at = now();
            $user->save();

            return $user;
        });

        // Con la facturación completa no hace falta aprobación manual: la organización se activa
        // al confirmar el correo y entonces se avisa (NuevaOrganizacionActiva).
        if (! ActivarOrganizacionRegistrada::cumple($organizacion)) {
            try {
                $superadmins = User::activos()->where('rol', Rol::Superadmin)->get();
                Notification::send($superadmins, new NuevaEmpresaPendiente($organizacion, $user));
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Registered envía el correo de verificación; si el correo falla, el registro sigue
        // (la persona puede pedir otro enlace desde la pantalla de verificación).
        try {
            event(new Registered($user));
        } catch (Throwable $e) {
            report($e);
        }

        Auth::login($user);

        return redirect(route('cuenta.estado', absolute: false));
    }
}
