<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

class CuentaController extends Controller
{
    public function estado(Request $request): View
    {
        return view('cuenta.estado', ['organizacion' => $request->user()->organizacion]);
    }
}
