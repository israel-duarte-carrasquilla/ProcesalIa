<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrganizacionActiva
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->rol?->esDePlataforma() && ! $user->organizacion?->estaActiva()) {
            return redirect()->route('cuenta.estado');
        }

        return $next($request);
    }
}
