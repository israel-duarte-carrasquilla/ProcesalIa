<?php

namespace App\Http\Controllers;

use App\Acciones\ActivarOrganizacionRegistrada;
use App\Enums\TipoIdentificacion;
use App\Http\Requests\Cuenta\CompletarFacturacionRequest;
use App\Support\Auditar;
use BackedEnum;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CuentaController extends Controller
{
    public function estado(Request $request): View
    {
        $organizacion = $request->user()->organizacion;

        return view('cuenta.estado', [
            'organizacion' => $organizacion,
            'correoVerificado' => $request->user()->hasVerifiedEmail(),
            'facturacionCompleta' => $organizacion !== null
                && ActivarOrganizacionRegistrada::facturacionCompletaYValida($organizacion),
            'puedeCompletarFacturacion' => ActivarOrganizacionRegistrada::puedeCompletarFacturacion($request->user()),
            'tipos' => TipoIdentificacion::cases(),
        ]);
    }

    public function facturacion(CompletarFacturacionRequest $request, ActivarOrganizacionRegistrada $activar): RedirectResponse
    {
        $user = $request->user();
        $org = $user->organizacion;

        DB::transaction(function () use ($org, $request, $user) {
            $org->fill($request->datos());
            $sucios = array_keys($org->getDirty());
            if ($sucios === []) {
                return;
            }
            $valor = fn ($v) => $v instanceof BackedEnum ? $v->value : $v;
            $antes = [];
            foreach ($sucios as $c) {
                $antes[$c] = $valor($org->getOriginal($c));
            }
            $org->save();
            $despues = [];
            foreach ($sucios as $c) {
                $despues[$c] = $valor($org->getAttribute($c));
            }
            Auditar::registrar('organizacion.facturacion_completada', $org, $antes, $despues, $user);
        });

        if ($activar->intentar($user)) {
            return redirect()->route('dashboard')->with('status', 'Tu organización está activa. Ya puedes usar ProcesalIA.');
        }

        return redirect()->route('cuenta.estado')->with('status', $user->hasVerifiedEmail()
            ? 'Guardamos los datos de facturación.'
            : 'Guardamos los datos de facturación. Confirma tu correo para empezar a usar ProcesalIA.');
    }
}
