<?php

namespace App\Http\Controllers\Plataforma;

use App\Acciones\DesactivarUsuario;
use App\Acciones\InvitarUsuario;
use App\Acciones\ReactivarUsuario;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Usuarios de la plataforma (sin organización): superadministrador y finanzas de plataforma. */
class UsuariosPlataformaController extends Controller
{
    public const ROLES = [
        'superadmin' => 'Superadministrador',
        'finanzas_plataforma' => 'Finanzas plataforma',
    ];

    public function index(): View
    {
        return view('plataforma.usuarios.plataforma', [
            'usuarios' => User::whereNull('organizacion_id')
                ->where(fn ($q) => $q->whereNull('rol')->orWhereIn('rol', array_keys(self::ROLES)))
                ->orderBy('name')->get(),
            'roles' => self::ROLES,
        ]);
    }

    public function store(Request $request, InvitarUsuario $invitar): RedirectResponse
    {
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'rol' => ['required', Rule::in(array_keys(self::ROLES))],
        ]);

        $resultado = $invitar->ejecutar(null, $request->user(), $datos['name'], $datos['email'], Rol::from($datos['rol']));

        return $this->volver($resultado->correoEnviado()
            ? 'Invitación enviada a '.$resultado->usuario->email.'.'
            : 'Usuario creado, pero el correo no se pudo enviar. Usa «Reenviar invitación».');
    }

    public function desactivar(Request $request, int $usuario, DesactivarUsuario $accion): RedirectResponse
    {
        $objetivo = $this->resolver($usuario);

        return $this->ejecutar(fn () => $accion->ejecutar($objetivo, $request->user()), 'Usuario desactivado.');
    }

    public function reactivar(Request $request, int $usuario, ReactivarUsuario $accion): RedirectResponse
    {
        $objetivo = $this->resolver($usuario);

        return $this->ejecutar(fn () => $accion->ejecutar($objetivo, $request->user()), 'Usuario reactivado.');
    }

    public function reenviar(Request $request, int $usuario, InvitarUsuario $invitar): RedirectResponse
    {
        $objetivo = $this->resolver($usuario);

        return $this->ejecutar(fn () => $invitar->reenviar($objetivo, $request->user()) ? 'Invitación reenviada.' : 'No se pudo enviar el correo. Inténtalo de nuevo más tarde.');
    }

    /** Solo usuarios de plataforma: uno de una organización => 404. */
    private function resolver(int $id): User
    {
        return User::whereNull('organizacion_id')->findOrFail($id);
    }

    private function ejecutar(callable $accion, ?string $mensaje = null): RedirectResponse
    {
        try {
            $resultado = $accion();
        } catch (DomainException $e) {
            return back()->withErrors(['usuario' => $e->getMessage()]);
        }

        return $this->volver($mensaje ?? (string) $resultado);
    }

    private function volver(string $mensaje): RedirectResponse
    {
        return redirect()->route('plataforma.usuarios.index')->with('status', $mensaje);
    }
}
