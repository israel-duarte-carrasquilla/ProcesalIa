<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        // El resultado no se informa: misma respuesta exista o no el correo, y también cuando el
        // broker limita el reenvío (ese límite solo ocurre con cuentas reales y lo delataría).
        Password::sendResetLink(
            [...$request->only('email'), fn ($query) => $query->whereNull('desactivado_at')]
        );

        return back()->with('status', __('Si el correo está registrado, te enviamos un enlace para restablecer la contraseña.'));
    }
}
