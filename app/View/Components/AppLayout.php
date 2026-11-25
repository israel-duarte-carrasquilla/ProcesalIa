<?php

namespace App\View\Components;

use App\Models\IncidenteFuente;
use Illuminate\View\Component;
use Illuminate\View\View;

class AppLayout extends Component
{
    /**
     * Get the view / contents that represents the component.
     */
    public function render(): View
    {
        return view('layouts.app', ['incidentesFuente' => IncidenteFuente::abiertosParaFranja()]);
    }
}
