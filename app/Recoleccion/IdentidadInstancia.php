<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Models\Instancia;

/**
 * Identidad de una instancia = radicado + cod_despacho. Una instancia privada (sin Detalle de
 * CPNU) toma un código provisional (el juzgado de radicación o P{idProceso}) que se confirma o
 * corrige cuando aparece el Detalle; un código real nunca se pisa.
 */
final class IdentidadInstancia
{
    /**
     * Instancia creada como privada (cod_despacho provisional = juzgado de radicación) que ahora
     * tiene Detalle: se toma el codDespachoCompleto. La instancia se halló por cpnu_id_proceso,
     * así que es la misma; si otra instancia ya tiene esa identidad, se conserva el provisional.
     */
    public function confirmarCodDespacho(Instancia $instancia, string $cod, ProcesoCpnu $p, ResultadoRecoleccion $r): void
    {
        if ($instancia->cod_despacho === $cod) {
            $instancia->cod_despacho_provisional = false;

            return;
        }
        if (! $this->liberarCodigo($instancia->radicado, $cod, $instancia->id, $r)) {
            $r->aviso('cpnu', "Proceso {$p->idProceso}: CPNU informa el despacho {$cod}, pero otra instancia ya lo tiene; se conserva el provisional {$instancia->cod_despacho}.");

            return;
        }
        $r->aviso('cpnu', "Proceso {$p->idProceso}: despacho provisional {$instancia->cod_despacho} corregido a {$cod} según el Detalle de CPNU.");
        $instancia->cod_despacho = $cod;
        $instancia->cod_despacho_provisional = false;
    }

    /** Instancia que ya tiene la identidad (radicado, cod_despacho), salvo $excepto. */
    public function ocupante(string $radicado, string $cod, ?int $excepto = null): ?Instancia
    {
        return Instancia::where('radicado', $radicado)->where('cod_despacho', $cod)
            ->when($excepto !== null, fn ($q) => $q->whereKeyNot($excepto))
            ->first();
    }

    /**
     * Deja libre (radicado, cod) para un código real del Detalle: si lo ocupa un código
     * provisional de otro proceso, ese pasa a P{idProceso}. false si lo ocupa un código real.
     */
    public function liberarCodigo(string $radicado, string $cod, ?int $excepto, ResultadoRecoleccion $r): bool
    {
        $ocupante = $this->ocupante($radicado, $cod, $excepto);
        if ($ocupante === null) {
            return true;
        }
        if (! $ocupante->cod_despacho_provisional || $ocupante->cpnu_id_proceso === null) {
            return false;
        }
        $nuevo = self::codigoProvisional((int) $ocupante->cpnu_id_proceso);
        $r->aviso('cpnu', "Proceso {$ocupante->cpnu_id_proceso}: su despacho provisional {$cod} es el de otro proceso según CPNU; pasa a {$nuevo}.");
        $ocupante->forceFill(['cod_despacho' => $nuevo])->save();

        return true;
    }

    /** Código provisional sin choque posible: "P" + id del proceso, al largo de cod_despacho (12). */
    public static function codigoProvisional(int $idProceso): string
    {
        return substr('P'.$idProceso, 0, 12);
    }
}
