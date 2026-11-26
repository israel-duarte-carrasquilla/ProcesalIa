<?php

namespace App\Http\Controllers\Plataforma;

use App\Acciones\CrearOrganizacionActiva;
use App\Acciones\InvitarUsuario;
use App\Enums\Rol;
use App\Enums\TipoIdentificacion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Plataforma\ActualizarOrganizacionRequest;
use App\Http\Requests\Plataforma\CrearOrganizacionRequest;
use App\Models\Organizacion;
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

    public function store(CrearOrganizacionRequest $request, CrearOrganizacionActiva $crear, InvitarUsuario $invitar): RedirectResponse
    {
        $datos = $request->datos();

        $super = $request->user();

        // Organización y primer administrador en una sola transacción; el correo sale después del commit.
        $admin = DB::transaction(function () use ($datos, $super, $crear, $invitar) {
            $org = $crear->ejecutar($datos['organizacion'], $datos, $super, ['admin_email' => $datos['email']]);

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

    public function edit(Organizacion $organizacion): View
    {
        return view('plataforma.organizaciones.edit', [
            'organizacion' => $organizacion,
            'tipos' => TipoIdentificacion::cases(),
        ]);
    }

    public function update(ActualizarOrganizacionRequest $request, Organizacion $organizacion): RedirectResponse
    {
        $organizacion->actualizarDatos($request->datos(), $request->user());

        return redirect()->route('plataforma.organizaciones.edit', $organizacion)
            ->with('status', 'Datos de la organización actualizados.');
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
