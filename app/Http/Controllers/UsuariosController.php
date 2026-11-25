<?php

namespace App\Http\Controllers;

use App\Acciones\CambiarRolUsuario;
use App\Acciones\DesactivarUsuario;
use App\Acciones\InvitarUsuario;
use App\Acciones\ReactivarUsuario;
use App\Enums\Rol;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UsuariosController extends Controller
{
    /** Roles asignables dentro de una organización, con su etiqueta. */
    public const ROLES = [
        'admin_organizacion' => 'Administrador',
        'abogado' => 'Abogado',
        'asistente' => 'Asistente',
        'analista' => 'Analista',
        'finanzas' => 'Finanzas',
    ];

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', User::class);

        $orgId = $request->user()->organizacion_id;
        abort_if($orgId === null, 403);

        return view('usuarios.index', [
            'usuarios' => User::where('organizacion_id', $orgId)
                ->where(fn ($q) => $q->whereNull('rol')
                    ->orWhereNotIn('rol', [Rol::Superadmin->value, Rol::FinanzasPlataforma->value]))
                ->orderBy('name')->get(),
            'roles' => self::ROLES,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', User::class);

        return view('usuarios.create', ['roles' => self::ROLES]);
    }

    public function store(Request $request, InvitarUsuario $invitar): RedirectResponse
    {
        Gate::authorize('create', User::class);

        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'rol' => ['required', Rule::in(array_keys(self::ROLES))],
        ]);

        $resultado = $invitar->ejecutar(
            $request->user()->organizacion,
            $request->user(),
            $datos['name'],
            $datos['email'],
            Rol::from($datos['rol']),
        );

        return redirect()->route('usuarios.index')->with('status', $resultado->correoEnviado()
            ? 'Invitación enviada a '.$resultado->usuario->email.'.'
            : 'Usuario creado, pero el correo no se pudo enviar. Usa «Reenviar invitación».');
    }

    public function rol(Request $request, int $usuario, CambiarRolUsuario $cambiar): RedirectResponse
    {
        $objetivo = $this->resolver($request, $usuario);
        $datos = $request->validate(['rol' => ['required', Rule::in(array_keys(self::ROLES))]]);

        return $this->ejecutar(fn () => $cambiar->ejecutar($objetivo, $request->user(), Rol::from($datos['rol'])), 'Rol actualizado.');
    }

    public function desactivar(Request $request, int $usuario, DesactivarUsuario $accion): RedirectResponse
    {
        $objetivo = $this->resolver($request, $usuario);

        return $this->ejecutar(fn () => $accion->ejecutar($objetivo, $request->user()), 'Usuario desactivado.');
    }

    public function reactivar(Request $request, int $usuario, ReactivarUsuario $accion): RedirectResponse
    {
        $objetivo = $this->resolver($request, $usuario);

        return $this->ejecutar(fn () => $accion->ejecutar($objetivo, $request->user()), 'Usuario reactivado.');
    }

    public function reenviar(Request $request, int $usuario, InvitarUsuario $invitar): RedirectResponse
    {
        $objetivo = $this->resolver($request, $usuario);

        return $this->ejecutar(function () use ($invitar, $objetivo, $request) {
            return $invitar->reenviar($objetivo, $request->user());
        }, null);
    }

    /** Resuelve explícitamente dentro de la organización del actor: otra organización => 404. */
    private function resolver(Request $request, int $id): User
    {
        Gate::authorize('viewAny', User::class);
        $orgId = $request->user()->organizacion_id;
        abort_if($orgId === null, 403);
        $objetivo = User::where('organizacion_id', $orgId)->findOrFail($id);
        Gate::authorize('manage', $objetivo);

        return $objetivo;
    }

    private function ejecutar(callable $accion, ?string $mensaje): RedirectResponse
    {
        try {
            $resultado = $accion();
        } catch (DomainException $e) {
            return back()->withErrors(['usuario' => $e->getMessage()]);
        }

        if ($mensaje === null) { // reenvío: el resultado dice si salió el correo
            return redirect()->route('usuarios.index')->with('status', $resultado
                ? 'Invitación reenviada.'
                : 'No se pudo enviar el correo. Inténtalo de nuevo más tarde.');
        }

        return redirect()->route('usuarios.index')->with('status', $mensaje);
    }
}
