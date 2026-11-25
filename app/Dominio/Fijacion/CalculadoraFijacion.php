<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

/**
 * Fachada de la regla de fijación y del vínculo PDF↔actuación para UNA instancia.
 *
 * Orden: (1) paso CPNU para todas; (2) vinculador con las fechas del paso 1;
 * (3) paso portal para las que siguen sin fecha, usando los vínculos (del vinculador y de
 * los documentos de CPNU); (4) el resto, por_confirmar.
 */
final class CalculadoraFijacion
{
    /**
     * @param  ActuacionDatos[]  $actuaciones
     * @param  PublicacionDatos[]  $publicaciones
     * @param  array<int, int[]>  $documentosCpnu  actuacionId => ids de publicaciones del portal
     *                                             que corresponden a su documento de CPNU
     */
    public function calcular(array $actuaciones, array $publicaciones, array $documentosCpnu = []): ResultadoCalculo
    {
        $regla = new ReglaFijacion();

        /** @var array<int, ?ResultadoFijacion> $resultados */
        $resultados = [];
        foreach ($actuaciones as $a) {
            $resultados[$a->id] = ReglaFijacion::esFijacionEstado($a)
                ? $regla->resultadoPropio($a, $publicaciones)
                : $regla->pasoCpnu($a, $actuaciones, $publicaciones);
        }

        $fechas = array_map(fn (?ResultadoFijacion $r) => $r?->fecha, $resultados);
        $ambiguas = array_map(fn (?ResultadoFijacion $r) => $r?->ambigua ?? false, $resultados);
        $vinculos = (new VinculadorPublicaciones())->vincular($actuaciones, $publicaciones, $fechas, $ambiguas);

        $vinculadas = $documentosCpnu;
        foreach ($vinculos as [$actuacionId, $publicacionId]) {
            $vinculadas[$actuacionId][] = $publicacionId;
        }

        foreach ($actuaciones as $a) {
            if ($resultados[$a->id] === null) {
                $resultados[$a->id] = $regla->pasoPortal($a, $vinculadas[$a->id] ?? [], $publicaciones)
                    ?? $regla->porConfirmar($a);
            }
        }

        return new ResultadoCalculo($resultados, $vinculos, $regla->fechasPublicaciones($publicaciones));
    }
}
