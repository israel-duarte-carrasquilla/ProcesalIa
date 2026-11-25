<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class PublicoController extends Controller
{
    public function inicio(): View|RedirectResponse
    {
        return auth()->check() ? redirect()->route('dashboard') : view('publica.inicio');
    }

    public function terminos(): View
    {
        return view('publica.terminos');
    }

    public function privacidad(): View
    {
        return view('publica.privacidad');
    }
}
