<?php

namespace App\Http\Controllers\Plataforma;

use App\Acciones\CrearOrganizacionActiva;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class OrganizacionesController extends Controller
{
    public function index(): View
    {
        return view('plataforma.organizaciones.index', [
            'organizaciones' => Organizacion::orderByDesc('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('plataforma.organizaciones.create');
    }

    public function store(Request $request, CrearOrganizacionActiva $crear): RedirectResponse
    {
        $datos = $request->validate([
            'organizacion' => ['required', 'string', 'max:255'],
            'nit' => ['nullable', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
        ]);

        $super = $request->user();

        $admin = DB::transaction(function () use ($datos, $super, $crear) {
            $org = $crear->ejecutar($datos['organizacion'], $datos['nit'] ?? null, $super, ['admin_email' => $datos['email']]);

            $admin = new User(['name' => $datos['name'], 'email' => $datos['email'], 'password' => Hash::make(Str::random(40))]);
            $admin->rol = Rol::AdminOrganizacion;
            $admin->organizacion_id = $org->id;
            $admin->save();

            return $admin;
        });

        Password::sendResetLink(['email' => $admin->email]);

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
