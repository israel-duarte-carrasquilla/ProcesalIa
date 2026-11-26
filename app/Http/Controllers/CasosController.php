<?php

namespace App\Http\Controllers;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Dominio\RadicadoInvalido;
use App\Enums\Rol;
use App\Models\Seguimiento;
use App\Models\User;
use App\Presentacion\LectorFicha;
use App\Support\Auditar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CasosController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Seguimiento::class);
        $user = $request->user();

        $consulta = Seguimiento::query()->with('caso')->orderBy('id', 'desc');

        if (! $user->rol->veTodosLosCasosDeSuOrganizacion()) {
            $consulta->whereHas('asignados', fn ($q) => $q->where('users.id', $user->id));
        }

        return view('casos.index', ['seguimientos' => $consulta->paginate(25)]);
    }

    public function create(): View
    {
        Gate::authorize('create', Seguimiento::class);

        return view('casos.create');
    }

    public function store(Request $request, SeguirCaso $seguirCaso): RedirectResponse
    {
        Gate::authorize('create', Seguimiento::class);

        $datos = $request->validate([
            'radicado' => ['required', 'string', 'max:100'],
            'alias' => ['nullable', 'string', 'max:255'],
            // Juzgado actual confirmado (opcional: sin él, CPNU dirá el juzgado).
            'cod_despacho_confirmado' => ['nullable', 'string', 'regex:/^\d{12}$/', 'bail',
                Rule::exists('catalogo_despachos', 'codigo')->where('activo', true)],
        ], [
            'cod_despacho_confirmado.regex' => 'El código del juzgado debe tener exactamente 12 dígitos.',
            'cod_despacho_confirmado.string' => 'El código del juzgado debe tener exactamente 12 dígitos.',
            'cod_despacho_confirmado.exists' => 'El juzgado elegido no está en el catálogo de despachos activos.',
        ]);

        try {
            $radicado = Radicado::desdeTexto($datos['radicado']);
        } catch (RadicadoInvalido $e) {
            throw ValidationException::withMessages(['radicado' => $e->getMessage()]);
        }

        $user = $request->user();
        $seguimiento = $seguirCaso->ejecutar($user->organizacion, $user, $radicado, [], $datos['alias'] ?? null,
            $datos['cod_despacho_confirmado'] ?? null);

        return redirect()->route('casos.show', $seguimiento)->with('status', 'Caso en seguimiento.');
    }

    public function show(Request $request, Seguimiento $seguimiento, LectorFicha $lector): View
    {
        $this->autorizarVista($request, $seguimiento);

        $seguimiento->load(['caso', 'asignados']);

        $candidatos = $request->user()->rol === Rol::AdminOrganizacion
            ? User::activos()->where('organizacion_id', $request->user()->organizacion_id)
                ->whereIn('rol', $this->rolesAsignables())
                ->orderBy('name')->get()
            : collect();

        return view('casos.show', [
            'seguimiento' => $seguimiento,
            'radicados' => $seguimiento->radicados(),
            'candidatos' => $candidatos,
        ] + $lector->ficha($seguimiento));
    }

    /** Publicaciones del caso sin instancia asignada (por revisar), paginadas. */
    public function sinAsignar(Request $request, Seguimiento $seguimiento, LectorFicha $lector): View
    {
        $this->autorizarVista($request, $seguimiento);
        $seguimiento->load('caso');

        return view('casos.sin-asignar', ['seguimiento' => $seguimiento, 'publicaciones' => $lector->sinAsignar($seguimiento)]);
    }

    /** Todas las actuaciones y publicaciones de una instancia seguida, paginadas. Instancia no seguida => 404. */
    public function instancia(Request $request, Seguimiento $seguimiento, string $instancia, LectorFicha $lector): View
    {
        $this->autorizarVista($request, $seguimiento);
        $seguimiento->load('caso');

        return view('casos.instancia', ['seguimiento' => $seguimiento] + $lector->instancia($seguimiento, (int) $instancia));
    }

    public function asignar(Request $request, Seguimiento $seguimiento): RedirectResponse
    {
        $this->autorizarVista($request, $seguimiento);
        Gate::authorize('asignar', $seguimiento);

        $datos = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')
                ->where('organizacion_id', $seguimiento->organizacion_id)
                ->whereNull('desactivado_at')
                ->whereIn('rol', $this->rolesAsignables())],
        ], ['user_id.exists' => 'El usuario no pertenece a su organización o su rol no puede ver casos.']);

        $cambios = $seguimiento->asignados()->syncWithoutDetaching([$datos['user_id']]);

        if ($cambios['attached'] !== []) {
            Auditar::registrar('caso.asignado', $seguimiento, null, ['user_id' => (int) $datos['user_id']], $request->user());
        }

        return back()->with('status', 'Asignación guardada.');
    }

    /** @return list<string> */
    private function rolesAsignables(): array
    {
        return array_values(array_map(
            fn (Rol $r) => $r->value,
            array_filter(Rol::cases(), fn (Rol $r) => $r->puedeSerAsignado()),
        ));
    }

    /** Un seguimiento no visible nunca revela su existencia: 404. */
    private function autorizarVista(Request $request, Seguimiento $seguimiento): void
    {
        abort_unless($request->user()->can('view', $seguimiento), 404);
    }
}
