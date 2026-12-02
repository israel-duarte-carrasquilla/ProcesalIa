<?php

namespace App\Http\Controllers;

use App\Models\Seguimiento;
use App\Presentacion\OpcionesJuzgados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Listas en cascada del registro de casos (Plan 2c, Task 9). JSON pequeño desde
 * catalogo_despachos activo (OpcionesJuzgados, en caché). Solo para quien puede registrar casos
 * en su organización (sesión, organización activa y SeguimientoPolicy::create).
 */
class JuzgadosController extends Controller
{
    public function __construct(private readonly OpcionesJuzgados $opciones) {}

    public function departamentos(): JsonResponse
    {
        $this->autorizar();

        return response()->json(['opciones' => $this->opciones->departamentos()]);
    }

    public function municipios(Request $request): JsonResponse
    {
        $this->autorizar();
        $d = $this->validar($request, ['departamento']);

        return response()->json(['opciones' => $this->opciones->municipios($d['departamento'])]);
    }

    public function entidades(Request $request): JsonResponse
    {
        $this->autorizar();
        $d = $this->validar($request, ['departamento', 'municipio']);

        return response()->json(['opciones' => $this->opciones->entidades($d['departamento'], $d['municipio'])]);
    }

    public function especialidades(Request $request): JsonResponse
    {
        $this->autorizar();
        $d = $this->validar($request, ['departamento', 'municipio', 'entidad']);

        return response()->json(['opciones' => $this->opciones->especialidades($d['departamento'], $d['municipio'], $d['entidad'])]);
    }

    /** Con los cuatro niveles, o con al menos 3 letras de texto (q) y los niveles que haya. */
    public function despachos(Request $request): JsonResponse
    {
        $this->autorizar();
        $conTexto = mb_strlen(trim((string) $request->query('q'))) >= 3;
        $d = $request->validate([
            'departamento' => ['nullable', 'regex:/^\d{2}$/', $conTexto ? 'nullable' : 'required'],
            'municipio' => ['nullable', 'regex:/^\d{3}$/', $conTexto ? 'nullable' : 'required'],
            'entidad' => ['nullable', 'regex:/^\d{2}$/', $conTexto ? 'nullable' : 'required'],
            'especialidad' => ['nullable', 'regex:/^\d{2}$/', $conTexto ? 'nullable' : 'required'],
            'q' => ['nullable', 'string', 'max:100'],
        ], self::mensajes() + [
            'especialidad.required' => 'Elija la especialidad o escriba al menos 3 letras del nombre del despacho.',
        ]);

        return response()->json(['opciones' => $this->opciones->despachos($d, $conTexto ? (string) $d['q'] : null)]);
    }

    /** Preselección: el despacho de un código de 12 dígitos (los primeros del radicado). */
    public function codigo(string $codigo): JsonResponse
    {
        $this->autorizar();
        $despacho = $this->opciones->despacho($codigo);

        return response()->json(['despacho' => $despacho], $despacho === null ? 404 : 200);
    }

    private function autorizar(): void
    {
        Gate::authorize('create', Seguimiento::class);
    }

    /**
     * @param  list<string>  $niveles  obligatorios
     * @return array<string, string>
     */
    private function validar(Request $request, array $niveles): array
    {
        $largo = ['departamento' => 2, 'municipio' => 3, 'entidad' => 2, 'especialidad' => 2];
        $reglas = [];
        foreach ($niveles as $n) {
            $reglas[$n] = ['required', 'regex:/^\d{'.$largo[$n].'}$/'];
        }

        return $request->validate($reglas, self::mensajes());
    }

    /** @return array<string, string> */
    private static function mensajes(): array
    {
        return [
            'departamento.required' => 'Elija el departamento.',
            'municipio.required' => 'Elija el municipio.',
            'entidad.required' => 'Elija la entidad.',
            'departamento.regex' => 'El código del departamento debe tener 2 dígitos.',
            'municipio.regex' => 'El código del municipio debe tener 3 dígitos.',
            'entidad.regex' => 'El código de la entidad debe tener 2 dígitos.',
            'especialidad.regex' => 'El código de la especialidad debe tener 2 dígitos.',
            'q.max' => 'El texto de búsqueda no puede superar 100 caracteres.',
        ];
    }
}
