<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

/**
 * Regla de fecha de fijación del estado (spec 6.5), para las actuaciones y publicaciones
 * de UNA instancia. Sin I/O.
 *
 * Pasos para cada actuación que no sea "Fijacion Estado":
 *  1. cpnu_fijacion: "Fijacion Estado" de la misma instancia con la misma fechaRegistro.
 *  2. portal_estado: estado del portal subido en el mismo lote (misma subidaAt exacta)
 *     que una providencia vinculada a la actuación.
 *  3. por_confirmar: fecha null.
 * Nunca se usa la fecha de subida ni fechas de texto libre (títulos, extractos, anotaciones).
 *
 * Los memoriales y demás escritos de las partes ("Agregar Memorial", etc.) no se notifican
 * por estado, pero NO tienen caso especial: pasan por las mismas reglas y normalmente
 * terminan en por_confirmar (no comparten fechaRegistro con una fijación).
 *
 * La orquestación (paso 1 → vinculador → paso 2) está en CalculadoraFijacion.
 */
final class ReglaFijacion
{
    /**
     * @param  ActuacionDatos[]  $actuacionesInstancia
     * @param  PublicacionDatos[]  $publicacionesInstancia
     * @param  array<int, int[]>  $documentosCpnu  actuacionId => ids de publicaciones con vínculo seguro
     * @return array<int, ResultadoFijacion>
     */
    public function calcular(array $actuacionesInstancia, array $publicacionesInstancia, array $documentosCpnu = []): array
    {
        return (new CalculadoraFijacion())
            ->calcular($actuacionesInstancia, $publicacionesInstancia, $documentosCpnu)
            ->resultados;
    }

    public static function esFijacionEstado(ActuacionDatos $actuacion): bool
    {
        return VinculadorPublicaciones::normalizar($actuacion->nombre) === 'fijacion estado';
    }

    /** Resultado de una actuación "Fijacion Estado": su propia fechaInicial (o fechaActuacion). */
    public function resultadoPropio(ActuacionDatos $fijacion, array $publicaciones): ResultadoFijacion
    {
        $fecha = self::fechaDeFijacion($fijacion);

        return new ResultadoFijacion($fecha, ResultadoFijacion::ORIGEN_PROPIA, $this->numeroEstado($fecha, $publicaciones));
    }

    /**
     * Paso 1. Devuelve null si no hay "Fijacion Estado" con la misma fechaRegistro.
     *
     * @param  ActuacionDatos[]  $actuaciones
     * @param  PublicacionDatos[]  $publicaciones
     */
    public function pasoCpnu(ActuacionDatos $actuacion, array $actuaciones, array $publicaciones): ?ResultadoFijacion
    {
        $registro = self::dia($actuacion->fechaRegistro);
        if ($registro === null) {
            return null;
        }

        $fechas = [];
        foreach ($actuaciones as $otra) {
            if ($otra->id !== $actuacion->id
                && self::esFijacionEstado($otra)
                && self::dia($otra->fechaRegistro) === $registro
                && ($f = self::fechaDeFijacion($otra)) !== null) {
                $fechas[$f] = true;
            }
        }

        if ($fechas === []) {
            return null;
        }

        $fechas = array_keys($fechas);
        sort($fechas);
        $fecha = $fechas[0];

        return new ResultadoFijacion(
            $fecha,
            ResultadoFijacion::ORIGEN_CPNU,
            $this->numeroEstado($fecha, $publicaciones),
            count($fechas) > 1,
            ...$this->termino($actuacion, $fecha),
        );
    }

    /**
     * Paso 2. Estado del mismo lote (subidaAt exacta) que alguna providencia vinculada.
     *
     * @param  int[]  $publicacionesVinculadas
     * @param  PublicacionDatos[]  $publicaciones
     */
    public function pasoPortal(ActuacionDatos $actuacion, array $publicacionesVinculadas, array $publicaciones): ?ResultadoFijacion
    {
        $porId = [];
        foreach ($publicaciones as $p) {
            $porId[$p->id] = $p;
        }

        $estados = [];
        foreach (array_unique($publicacionesVinculadas) as $id) {
            $prov = $porId[$id] ?? null;
            if ($prov === null || $prov->tipo !== PublicacionDatos::PROVIDENCIA || $prov->subidaAt === null) {
                continue;
            }
            foreach ($publicaciones as $p) {
                if ($p->tipo === PublicacionDatos::ESTADO
                    && $p->subidaAt === $prov->subidaAt
                    && self::dia($p->fechaFijacionEstado) !== null) {
                    $estados[$p->id] = $p;
                }
            }
        }

        if ($estados === []) {
            return null;
        }

        $fechas = array_values(array_unique(array_map(fn (PublicacionDatos $e) => self::dia($e->fechaFijacionEstado), $estados)));
        sort($fechas);
        $fecha = $fechas[0];

        $numeros = [];
        foreach ($estados as $e) {
            if (self::dia($e->fechaFijacionEstado) === $fecha) {
                $numeros[(string) $e->numeroEstado] = $e->numeroEstado;
            }
        }

        return new ResultadoFijacion(
            $fecha,
            ResultadoFijacion::ORIGEN_PORTAL,
            count($numeros) === 1 ? array_values($numeros)[0] : null,
            count($fechas) > 1,
            ...$this->termino($actuacion, $fecha),
        );
    }

    /** Paso 3. */
    public function porConfirmar(ActuacionDatos $actuacion): ResultadoFijacion
    {
        return new ResultadoFijacion(null, ResultadoFijacion::ORIGEN_POR_CONFIRMAR, null, false, ...$this->termino($actuacion, null));
    }

    /**
     * Fecha de fijación de cada publicación: el estado, la de su nombre; la providencia, la del
     * estado de su mismo lote (misma subidaAt exacta). Null si no hay estado o si los estados
     * del lote no coinciden.
     *
     * @param  PublicacionDatos[]  $publicaciones
     * @return array<int, ?string>
     */
    public function fechasPublicaciones(array $publicaciones): array
    {
        $porLote = [];
        foreach ($publicaciones as $p) {
            if ($p->tipo === PublicacionDatos::ESTADO && $p->subidaAt !== null && ($f = self::dia($p->fechaFijacionEstado)) !== null) {
                $porLote[$p->subidaAt][$f] = true;
            }
        }

        $fechas = [];
        foreach ($publicaciones as $p) {
            $fechas[$p->id] = match ($p->tipo) {
                PublicacionDatos::ESTADO => self::dia($p->fechaFijacionEstado),
                PublicacionDatos::PROVIDENCIA => ($p->subidaAt !== null && count($porLote[$p->subidaAt] ?? []) === 1)
                    ? (string) array_key_first($porLote[$p->subidaAt])
                    : null,
                default => null,
            };
        }

        return $fechas;
    }

    /**
     * Número del estado del portal fijado en esa fecha; null si no hay o hay más de uno.
     *
     * @param  PublicacionDatos[]  $publicaciones
     */
    public function numeroEstado(?string $fecha, array $publicaciones): ?string
    {
        if ($fecha === null) {
            return null;
        }

        $numeros = [];
        foreach ($publicaciones as $p) {
            if ($p->tipo === PublicacionDatos::ESTADO && self::dia($p->fechaFijacionEstado) === $fecha) {
                $numeros[(string) $p->numeroEstado] = $p->numeroEstado;
            }
        }

        return count($numeros) === 1 ? array_values($numeros)[0] : null;
    }

    /**
     * fechaInicial/fechaFinal como término solo si no son la marca de la fijación:
     * - ambas presentes y distintas → término;
     * - iguales y distintas de la fecha de fijación conocida → término de un día;
     * - iguales y fecha de fijación desconocida → no se puede saber: sin término.
     *
     * @return array{0:?string,1:?string}
     */
    private function termino(ActuacionDatos $actuacion, ?string $fechaFijacion): array
    {
        $inicial = self::dia($actuacion->fechaInicial);
        $final = self::dia($actuacion->fechaFinal);

        if ($inicial === null || $final === null) {
            return [null, null];
        }
        if ($inicial !== $final || ($fechaFijacion !== null && $inicial !== $fechaFijacion)) {
            return [$inicial, $final];
        }

        return [null, null];
    }

    private static function fechaDeFijacion(ActuacionDatos $fijacion): ?string
    {
        return self::dia($fijacion->fechaInicial) ?? self::dia($fijacion->fechaActuacion);
    }

    /** 'Y-m-d' (o fecha-hora ISO) → 'Y-m-d'; vacío → null. */
    public static function dia(?string $fecha): ?string
    {
        $fecha = $fecha === null ? '' : trim($fecha);

        return $fecha === '' ? null : substr($fecha, 0, 10);
    }
}
