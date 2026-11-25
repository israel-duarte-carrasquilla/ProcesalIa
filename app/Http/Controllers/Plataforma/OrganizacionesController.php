<?php

namespace App\Http\Controllers\Plataforma;

use App\Acciones\CrearOrganizacionActiva;
use App\Acciones\InvitarUsuario;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OrganizacionesController extends Controller
{
    public function index(): View
    {
        return view('plataforma.organizaciones.index', [
            'organizaciones' => Organizacion::withCount(['usuarios as usuarios_activos_count' => fn ($q) => $q->whereNull('desactivado_at')])->orderByDesc('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('plataforma.organizaciones.create');
    }

    public function store(Request $request, CrearOrganizacionActiva $crear, InvitarUsuario $invitar): RedirectResponse
    {
        $datos = $request->validate([
            'organizacion' => ['required', 'string', 'max:255'],
            'nit' => ['nullable', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
        ], ['email.unique' => InvitarUsuario::MENSAJE_CORREO_TOMADO]);

        $super = $request->user();

        // Organización y primer administrador en una sola transacción; el correo sale después del commit.
        $admin = DB::transaction(function () use ($datos, $super, $crear, $invitar) {
            $org = $crear->ejecutar($datos['organizacion'], $datos['nit'] ?? null, $super, ['admin_email' => $datos['email']]);

            return $invitar->crear($org, $super, $datos['name'], $datos['email'], Rol::AdminOrganizacion);
        }, 3);

        $enviado = $invitar->enviar($admin);

        if (! $enviado) {
            return redirect()->route('plataforma.organizaciones.index')
                ->with('status', 'Organización creada, pero no se pudo enviar el correo de invitación. Reenvíalo desde la gestión de usuarios.');
        }

        return redirect()->route('plataforma.organizaciones.index')
            ->with('status', 'Organización creada. Se envió al administrador un enlace para definir su contraseña.');
    }

    public function aprobar(Request $request, Organizacion $organizacion): RedirectResponse
    {
        return $this->transicion(fn () => $organizacion->aprobar($request->user()), 'Organización aprobada.');
    }

    public function rechazar(Request $request, Organizacion $organizacion): RedirectResponse
    {
        return $this->transicion(fn () => $organizacion->rechazar($request->user()), 'Organización rechazada.');
    }

    public function suspender(Request $request, Organizacion $organizacion): RedirectResponse
    {
        return $this->transicion(fn () => $organizacion->suspender($request->user()), 'Organización suspendida.');
    }

    private function transicion(callable $accion, string $mensaje): RedirectResponse
    {
        try {
            $accion();
        } catch (\LogicException $e) {
            return redirect()->route('plataforma.organizaciones.index')->withErrors(['estado' => $e->getMessage()]);
        }

        return redirect()->route('plataforma.organizaciones.index')->with('status', $mensaje);
    }
}
