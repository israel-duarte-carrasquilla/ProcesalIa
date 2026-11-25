<?php

namespace App\Http\Controllers\Plataforma;

use App\Http\Controllers\Controller;
use App\Presentacion\LectorRecolector;
use Illuminate\View\View;

/** Estado del recolector para el superadministrador (ruta con middleware superadmin). Sin datos de casos. */
class RecolectorController extends Controller
{
    public function index(LectorRecolector $lector): View
    {
        return view('plataforma.recolector.index', $lector->resumen());
    }
}
