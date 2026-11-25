<?php

namespace App\Http\Controllers\Plataforma;

use App\Acciones\CambiarRolUsuario;
use App\Acciones\DesactivarUsuario;
use App\Acciones\InvitarUsuario;
use App\Acciones\ReactivarUsuario;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Controllers\UsuariosController;
use App\Models\Organizacion;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Gestión, por el superadministrador, de los usuarios de una organización (nunca sus casos). */
class UsuariosOrganizacionController extends Controller
{
    public function index(Organizacion $organizacion): View
    {
        return view('plataforma.usuarios.organizacion', [
            'organizacion' => $organizacion,
            'usuarios' => User::where('organizacion_id', $organizacion->id)->orderBy('name')->get(),
            'roles' => UsuariosController::ROLES,
        ]);
    }

    public function store(Request $request, Organizacion $organizacion, InvitarUsuario $invitar): RedirectResponse
    {
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'rol' => ['required', Rule::in(array_keys(UsuariosController::ROLES))],
        ]);

        $resultado = $invitar->ejecutar($organizacion, $request->user(), $datos['name'], $datos['email'], Rol::from($datos['rol']));

        return $this->volver($organizacion, $resultado->correoEnviado()
            ? 'Invitación enviada a '.$resultado->usuario->email.'.'
            : 'Usuario creado, pero el correo no se pudo enviar. Usa «Reenviar invitación».');
    }

    public function rol(Request $request, Organizacion $organizacion, int $usuario, CambiarRolUsuario $cambiar): RedirectResponse
    {
        $objetivo = $this->resolver($organizacion, $usuario);
        $datos = $request->validate(['rol' => ['required', Rule::in(array_keys(UsuariosController::ROLES))]]);

        return $this->ejecutar($organizacion, fn () => $cambiar->ejecutar($objetivo, $request->user(), Rol::from($datos['rol'])), 'Rol actualizado.');
    }

    public function desactivar(Request $request, Organizacion $organizacion, int $usuario, DesactivarUsuario $accion): RedirectResponse
    {
        $objetivo = $this->resolver($organizacion, $usuario);

        return $this->ejecutar($organizacion, fn () => $accion->ejecutar($objetivo, $request->user()), 'Usuario desactivado.');
    }

    public function reactivar(Request $request, Organizacion $organizacion, int $usuario, ReactivarUsuario $accion): RedirectResponse
    {
        $objetivo = $this->resolver($organizacion, $usuario);

        return $this->ejecutar($organizacion, fn () => $accion->ejecutar($objetivo, $request->user()), 'Usuario reactivado.');
    }

    public function reenviar(Request $request, Organizacion $organizacion, int $usuario, InvitarUsuario $invitar): RedirectResponse
    {
        $objetivo = $this->resolver($organizacion, $usuario);

        return $this->ejecutar($organizacion, fn () => $invitar->reenviar($objetivo, $request->user()) ? 'Invitación reenviada.' : 'No se pudo enviar el correo. Inténtalo de nuevo más tarde.');
    }

    /** El usuario debe pertenecer a la organización de la URL: si no, 404. */
    private function resolver(Organizacion $organizacion, int $id): User
    {
        return User::where('organizacion_id', $organizacion->id)->findOrFail($id);
    }

    private function ejecutar(Organizacion $organizacion, callable $accion, ?string $mensaje = null): RedirectResponse
    {
        try {
            $resultado = $accion();
        } catch (DomainException $e) {
            return back()->withErrors(['usuario' => $e->getMessage()]);
        }

        return $this->volver($organizacion, $mensaje ?? (string) $resultado);
    }

    private function volver(Organizacion $organizacion, string $mensaje): RedirectResponse
    {
        return redirect()->route('plataforma.organizaciones.usuarios.index', $organizacion)->with('status', $mensaje);
    }
}
