<?php

declare(strict_types=1);

namespace App\Dominio\Fijacion;

/**
 * Vínculo PDF (providencia del portal) ↔ actuación de CPNU (spec 6.5). Sin I/O.
 *
 * Candidatas de una actuación: providencias de la misma instancia cuya fecha de fijación
 * (la del estado de su lote) coincide con la fecha de fijación de la actuación.
 * - Una sola actuación y una sola providencia en esa fecha → alta.
 * - Si no, se emparejan por palabras normalizadas del nombre de la actuación en
 *   título + extracto; emparejamiento único en ambos sentidos (la actuación encaja con una
 *   sola candidata y esa candidata con una sola actuación) → alta.
 * - En cualquier otro caso, todas las candidatas como por_revisar.
 *
 * Si la fecha de la actuación es ambigua (varias fijaciones posibles), todos sus vínculos
 * son por_revisar: una fecha dudosa no puede producir un vínculo seguro.
 *
 * Las actuaciones con documento de CPNU (vínculo seguro) no reciben vínculos, pero sí
 * cuentan al decidir si una providencia es única o la reclaman varias actuaciones.
 */
final class VinculadorPublicaciones
{
    public const ALTA = 'alta';

    public const POR_REVISAR = 'por_revisar';

    /**
     * @param  ActuacionDatos[]  $actuaciones
     * @param  PublicacionDatos[]  $publicaciones
     * @param  array<int, ?string>  $fechasPorActuacion  actuacionId => fecha de fijación calculada
     * @param  array<int, bool>  $ambiguasPorActuacion  actuacionId => la fecha es ambigua
     * @return list<array{0:int,1:int,2:string}>  [actuacionId, publicacionId, confianza]
     */
    public function vincular(array $actuaciones, array $publicaciones, array $fechasPorActuacion, array $ambiguasPorActuacion = []): array
    {
        $fechasPub = (new ReglaFijacion())->fechasPublicaciones($publicaciones);

        $actPorFecha = [];
        foreach ($actuaciones as $a) {
            $fecha = ReglaFijacion::dia($fechasPorActuacion[$a->id] ?? null);
            if ($fecha !== null && ! ReglaFijacion::esFijacionEstado($a)) {
                $actPorFecha[$fecha][] = $a;
            }
        }

        $provPorFecha = [];
        foreach ($publicaciones as $p) {
            if ($p->tipo === PublicacionDatos::PROVIDENCIA && ($fechasPub[$p->id] ?? null) !== null) {
                $provPorFecha[$fechasPub[$p->id]][] = $p;
            }
        }

        $vinculos = [];
        foreach ($actPorFecha as $fecha => $grupo) {
            $candidatas = $provPorFecha[$fecha] ?? [];
            if ($candidatas === []) {
                continue;
            }

            if (count($grupo) === 1 && count($candidatas) === 1) {
                $a = $grupo[0];
                if (! $a->tieneDocumentoCpnu) {
                    $vinculos[] = [$a->id, $candidatas[0]->id, ($ambiguasPorActuacion[$a->id] ?? false) ? self::POR_REVISAR : self::ALTA];
                }

                continue;
            }

            // Emparejamientos por palabras: actuacionId => [publicacionId, ...]
            $encajes = [];
            $reclamos = [];
            foreach ($grupo as $a) {
                $encajes[$a->id] = [];
                foreach ($candidatas as $p) {
                    if (self::encaja($a->nombre, $p)) {
                        $encajes[$a->id][] = $p->id;
                        $reclamos[$p->id] = ($reclamos[$p->id] ?? 0) + 1;
                    }
                }
            }

            foreach ($grupo as $a) {
                if ($a->tieneDocumentoCpnu) {
                    continue;
                }
                if (! ($ambiguasPorActuacion[$a->id] ?? false)
                    && count($encajes[$a->id]) === 1 && $reclamos[$encajes[$a->id][0]] === 1) {
                    $vinculos[] = [$a->id, $encajes[$a->id][0], self::ALTA];

                    continue;
                }
                foreach ($candidatas as $p) {
                    $vinculos[] = [$a->id, $p->id, self::POR_REVISAR];
                }
            }
        }

        return $vinculos;
    }

    /** Todas las palabras del nombre de la actuación aparecen como palabras en título + extracto. */
    private static function encaja(string $nombreActuacion, PublicacionDatos $p): bool
    {
        $palabras = array_filter(explode(' ', self::normalizar($nombreActuacion)));
        if ($palabras === []) {
            return false;
        }

        $texto = array_flip(explode(' ', self::normalizar($p->titulo.' '.($p->extracto ?? ''))));

        foreach ($palabras as $palabra) {
            if (! isset($texto[$palabra])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Separa CamelCase ("AutoFijaFecha" → "Auto Fija Fecha"), quita tildes, pasa a minúsculas,
     * reemplaza lo que no sea letra o dígito por espacio y colapsa espacios.
     */
    public static function normalizar(string $texto): string
    {
        $texto = (string) preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', $texto);
        $texto = (string) preg_replace('/(\p{L})(\p{N})|(\p{N})(\p{L})/u', '$1$3 $2$4', $texto);
        $texto = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        ]);
        $texto = strtolower($texto);
        $texto = (string) preg_replace('/[^a-z0-9]+/', ' ', $texto);

        return trim($texto);
    }
}
