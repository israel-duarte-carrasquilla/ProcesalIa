<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\NuevaEmpresaPendiente;
use Illuminate\Support\Facades\Notification;
use Throwable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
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
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'organizacion' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'acepta_terminos' => ['accepted'],
        ], [
            'acepta_terminos.accepted' => 'Debes aceptar los términos y condiciones.',
        ]);

        $organizacion = null;
        $user = DB::transaction(function () use ($request, &$organizacion) {
            $organizacion = Organizacion::create([
                'nombre' => $request->organizacion,
                'origen' => 'registro',
                'terminos_version_aceptada' => config('procesalia.terminos_version'),
                'terminos_aceptados_at' => now(),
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

        try {
            $superadmins = User::activos()->where('rol', Rol::Superadmin)->get();
            Notification::send($superadmins, new NuevaEmpresaPendiente($organizacion, $user));
        } catch (Throwable $e) {
            report($e);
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
