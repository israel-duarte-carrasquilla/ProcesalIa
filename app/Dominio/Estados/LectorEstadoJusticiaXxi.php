<?php

declare(strict_types=1);

namespace App\Dominio\Estados;

/**
 * Lee el texto de un estado generado por Justicia XXI (rptFijacionEstado), tal como lo entrega
 * smalot/pdfparser. Lógica pura: no hace I/O.
 *
 * Forma del texto de pdfparser (verificada con un estado real):
 * - Cada página empieza con el encabezado y el pie juntos: "REPUBLICA DE COLOMBIA ...", el
 *   juzgado, "Estado No. N De <día>, DD De <mes> De AAAA", "Número de Registros: N", el párrafo
 *   de fijación, la firma y el código de verificación; luego "FIJACION ESTADOS" y los títulos
 *   de columna. Las páginas se separan con una línea vacía.
 * - Cada fila sale celda por celda: la primera línea empieza con el radicado (23 dígitos) seguido
 *   de la clase; luego las líneas de clase, demandante y demandado; luego una línea con la fecha
 *   del auto (DD/MM/AAAA) y el comienzo de la anotación, que puede seguir en las líneas
 *   siguientes. Si la celda del demandado está vacía, la fecha va precedida de un tabulador; si
 *   el demandado es corto, comparte la línea con la fecha.
 */
final class LectorEstadoJusticiaXxi
{
    private const MESES = [
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10,
        'noviembre' => 11, 'diciembre' => 12,
    ];

    /** Títulos de columna que siguen a "FIJACION ESTADOS" (normalizados a minúsculas sin tildes). */
    private const TITULOS_COLUMNA = [
        'radicacion clase demandante demandado fecha', 'auto', 'auto / anotacion', 'fecha auto',
        'fecha', 'radicacion', 'clase', 'demandante', 'demandado',
    ];

    /** Devuelve null si el texto no tiene el formato de Justicia XXI (el llamador usa otra vía). */
    public function leer(string $texto): ?EstadoLeido
    {
        $lineas = $this->lineas($texto);
        if ($lineas === null) {
            return null;
        }

        $tieneTabla = false;
        foreach ($lineas as $l) {
            if ($this->esInicioTabla($l)) {
                $tieneTabla = true;
                break;
            }
        }
        if (! $tieneTabla) {
            return null;
        }

        $encabezado = $this->encabezado($lineas);
        if ($encabezado === null) {
            return null;
        }

        $registros = null;
        foreach ($lineas as $l) {
            if (preg_match('/^N\S{0,2}mero\s+de\s+Registros\s*:?\s*(\d+)/iu', $l, $m)) {
                $registros = (int) $m[1];
                break;
            }
        }

        $filas = $this->filas($lineas);

        $sinFecha = false;
        foreach ($filas as $f) {
            $sinFecha = $sinFecha || $f->fechaAuto === null;
        }

        return new EstadoLeido(
            juzgado: $encabezado['juzgado'],
            numero: $encabezado['numero'],
            fecha: $encabezado['fecha'],
            filas: $filas,
            registrosDeclarados: $registros,
            incompleto: $sinFecha || ($registros !== null && $registros !== count($filas)),
        );
    }

    /** @return list<string>|null líneas sin espacios repetidos ni en los bordes */
    private function lineas(string $texto): ?array
    {
        $partes = preg_split('/\R/u', $texto);
        if ($partes === false) {
            return null; // UTF-8 inválido
        }

        return array_map(
            fn (string $l) => trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $l)),
            $partes,
        );
    }

    private function esInicioTabla(string $linea): bool
    {
        return (bool) preg_match('/^FIJACI[OÓ]N\s+ESTADOS$/iu', $linea);
    }

    private function esInicioPagina(string $linea): bool
    {
        return (bool) preg_match('/^REP[UÚ]BLICA\s+DE\s+COLOMBIA\b/iu', $linea);
    }

    /**
     * Juzgado, número y fecha de la primera línea "Estado No. N De <día>, DD De <mes> De AAAA"
     * con fecha válida. El juzgado es la línea no vacía anterior.
     *
     * @param  list<string>  $lineas
     * @return array{juzgado: string, numero: string, fecha: string}|null
     */
    private function encabezado(array $lineas): ?array
    {
        foreach ($lineas as $i => $l) {
            if (! preg_match('/\bEstado\s+No\b/iu', $l)) {
                continue;
            }
            $fecha = $this->fechaEncabezado($l);
            if ($fecha === null) {
                continue;
            }

            $juzgado = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                if ($lineas[$j] === '') {
                    continue;
                }
                if (! $this->esInicioPagina($lineas[$j]) && ! preg_match('/^P[UÚ]BLICO$/iu', $lineas[$j])) {
                    $juzgado = $lineas[$j];
                }
                break;
            }
            if ($juzgado === null) {
                return null;
            }

            $numero = preg_match('/\bEstado\s+No\.?\s*(\d+)/iu', $l, $m) ? $m[1] : '';

            return ['juzgado' => $juzgado, 'numero' => $numero, 'fecha' => $fecha];
        }

        return null;
    }

    private function fechaEncabezado(string $linea): ?string
    {
        if (! preg_match('/\bDe\s+\p{L}+\s*,\s*(\d{1,2})\s+De\s+(\p{L}+)\s+De\s+(\d{4})\b/iu', $linea, $m)) {
            return null;
        }
        $mes = self::MESES[$this->sinTildes(mb_strtolower($m[2], 'UTF-8'))] ?? null;
        $dia = (int) $m[1];
        $anio = (int) $m[3];
        if ($mes === null || ! checkdate($mes, $dia, $anio)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $anio, $mes, $dia);
    }

    /**
     * Filas de la tabla. Una fila empieza en una línea cuyo primer token tiene exactamente 23
     * dígitos; un radicado citado más adelante en la línea (p. ej. en la anotación) no abre fila.
     * La anotación va desde lo que sigue a la primera fecha DD/MM/AAAA de la fila hasta la
     * siguiente fila o el fin de la página. Una fila partida entre páginas sin haber llegado a su
     * fecha sigue abierta tras el encabezado de la página siguiente.
     *
     * @param  list<string>  $lineas
     * @return list<FilaEstado>
     */
    private function filas(array $lineas): array
    {
        $filas = [];
        $enTabla = false;
        $tras = false; // justo después de "FIJACION ESTADOS": saltar títulos de columna
        /** @var array{radicado: string, fecha: ?string, anotacion: list<string>}|null $actual */
        $actual = null;

        $cerrar = function () use (&$actual, &$filas): void {
            if ($actual !== null) {
                $filas[] = new FilaEstado($actual['radicado'], $actual['fecha'], implode(' ', $actual['anotacion']));
                $actual = null;
            }
        };

        foreach ($lineas as $l) {
            if ($this->esInicioPagina($l)) {
                if ($actual !== null && $actual['fecha'] !== null) {
                    $cerrar();
                }
                $enTabla = false;

                continue;
            }
            if ($this->esInicioTabla($l)) {
                $enTabla = true;
                $tras = true;

                continue;
            }
            if (! $enTabla) {
                continue;
            }
            if ($l === '') {
                // Fin de página: la anotación no sigue en la página siguiente.
                if ($actual !== null && $actual['fecha'] !== null) {
                    $cerrar();
                }

                continue;
            }
            if ($tras && in_array($this->sinTildes(mb_strtolower($l, 'UTF-8')), self::TITULOS_COLUMNA, true)) {
                continue;
            }
            $tras = false;

            if (preg_match('/^(\d{23})(?:\s+(.*))?$/u', $l, $m)) {
                $cerrar();
                $actual = ['radicado' => $m[1], 'fecha' => null, 'anotacion' => []];
                $l = $m[2] ?? '';
            } elseif ($actual === null) {
                continue;
            }

            if ($actual['fecha'] === null) {
                if (preg_match('/(?<!\d)(\d{2})\/(\d{2})\/(\d{4})(?!\d)/', $l, $f, PREG_OFFSET_CAPTURE)
                    && checkdate((int) $f[2][0], (int) $f[1][0], (int) $f[3][0])) {
                    $actual['fecha'] = sprintf('%s-%s-%s', $f[3][0], $f[2][0], $f[1][0]);
                    $l = trim(substr($l, $f[0][1] + strlen($f[0][0])));
                } else {
                    continue; // clase o partes: no se guardan
                }
            }
            if ($l !== '') {
                $actual['anotacion'][] = $l;
            }
        }
        $cerrar();

        return $filas;
    }

    private function sinTildes(string $s): string
    {
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }
}
