<?php

namespace App\Http\Controllers;

use App\Enums\Rol;
use App\Importacion\ImportadorCasos;
use App\Importacion\LectorListado;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class ImportacionController extends Controller
{
    private const MAX_FILAS = 1000;

    public function create(Request $request): View
    {
        $this->autorizar($request);

        return view('importacion.create');
    }

    public function store(Request $request, LectorListado $lector, ImportadorCasos $importador): View
    {
        $this->autorizar($request);

        $request->validate([
            'archivo' => ['required', 'file', 'extensions:csv', 'mimetypes:text/csv,text/plain,application/csv', 'max:2048'],
        ], [
            'archivo.extensions' => 'El archivo debe ser CSV. En Excel use "Guardar como" y elija CSV.',
            'archivo.mimetypes' => 'El archivo debe ser CSV. En Excel use "Guardar como" y elija CSV.',
            'archivo.max' => 'El archivo no puede superar 2 MB.',
        ]);

        try {
            $filas = $lector->desdeCsv($request->file('archivo')->getRealPath());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['archivo' => $e->getMessage()])->throwResponse();
        }

        if (count($filas) > self::MAX_FILAS) {
            return back()->withErrors(['archivo' => 'El archivo supera 1.000 filas; divídalo.'])->throwResponse();
        }

        set_time_limit(300);

        $user = $request->user();

        return view('importacion.resultado', ['resultado' => $importador->importar($user->organizacion, $user, $filas)]);
    }

    private function autorizar(Request $request): void
    {
        abort_unless($request->user()->rol === Rol::AdminOrganizacion, 403);
    }
}
