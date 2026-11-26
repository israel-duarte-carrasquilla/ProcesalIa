<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auditar;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request): View
    {
        return view('auth.reset-password', ['request' => $request]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'invitacion' => ['nullable', 'boolean'],
        ]);

        $esInvitacion = $request->boolean('invitacion');
        $aceptada = false;

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        // Las invitaciones usan su propio broker (vence en 7 días); los usuarios desactivados no entran.
        $status = Password::broker($esInvitacion ? 'invitaciones' : null)->reset(
            [
                ...$request->only('email', 'password', 'password_confirmation', 'token'),
                fn ($query) => $esInvitacion
                    ? $query->whereNull('desactivado_at')->whereNull('invitacion_aceptada_at')
                    : $query->whereNull('desactivado_at'),
            ],
            function (User $user) use ($request, $esInvitacion, &$aceptada) {
                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'remember_token' => Str::random(60),
                ]);
                // Quien define su contraseña desde su correo (invitación o restablecimiento) ya no está pendiente.
                $recienAceptada = $user->invitacion_aceptada_at === null;
                if ($recienAceptada) {
                    $user->invitacion_aceptada_at = now();
                }
                $aceptada = $esInvitacion;
                $user->save();

                // El enlace llegó a su correo: el correo queda verificado. Verified se emite solo si no
                // lo estaba, para que la activación automática de la organización corra una sola vez.
                if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
                    event(new Verified($user));
                }

                if ($recienAceptada) {
                    Auditar::registrar('usuario.invitacion_aceptada', $user, ['invitacion_aceptada_at' => null], [
                        'invitacion_aceptada_at' => $user->invitacion_aceptada_at->toIso8601String(),
                    ], $user);
                }

                event(new PasswordReset($user));
            }
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        if ($status == Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', $aceptada ? 'Contraseña definida. Ya puedes ingresar.' : __($status));
        }

        $mensaje = $esInvitacion && in_array($status, [Password::INVALID_TOKEN, Password::INVALID_USER], true)
            ? 'El enlace ya no es válido. Pide a tu administrador que te reenvíe la invitación.'
            : __($status);

        return back()->withInput($request->only('email', 'invitacion'))
            ->withErrors(['email' => $mensaje]);
    }
}
