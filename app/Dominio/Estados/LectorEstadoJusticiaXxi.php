<?php

declare(strict_types=1);

namespace App\Dominio\Estados;

/**
 * Lee el texto de los estados generados por Justicia XXI (rptFijacionEstado), tal como lo entrega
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
 *
 * Un PDF puede traer varios estados: se separan en cada encabezado "Estado No." cuyo número o
 * fecha cambia. El mismo estado repetido en varias páginas es uno solo.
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

    /**
     * @return list<EstadoLeido> lista vacía si el texto no tiene el formato de Justicia XXI (el
     *                           llamador usa otra vía)
     */
    public function leer(string $texto): array
    {
        $lineas = $this->lineas($texto);
        if ($lineas === null) {
            return [];
        }

        $segmentos = $this->segmentos($lineas);
        if ($segmentos === null) {
            return [];
        }

        $estados = [];
        foreach ($segmentos as $s) {
            $filas = $this->filas($s['lineas']);
            $sinFecha = false;
            foreach ($filas as $f) {
                $sinFecha = $sinFecha || $f->fechaAuto === null;
            }
            $estados[] = new EstadoLeido(
                juzgado: $s['juzgado'],
                numero: $s['numero'],
                fecha: $s['fecha'],
                filas: $filas,
                registrosDeclarados: $s['registros'],
                incompleto: $sinFecha || $s['registros'] === null || $s['registros'] !== count($filas),
            );
        }

        return $estados;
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

    /**
     * Primera pasada: separa los estados y deja, de cada uno, solo las líneas de la tabla (sin
     * encabezados, pies, títulos de columna ni líneas vacías), en orden y a través de páginas.
     *
     * @param  list<string>  $lineas
     * @return list<array{juzgado: string, numero: string, fecha: string, registros: ?int, lineas: list<string>}>|null
     *                                                                                                                 null si no hay "FIJACION ESTADOS"
     */
    private function segmentos(array $lineas): ?array
    {
        $segmentos = [];
        $actual = null; // índice en $segmentos
        $registrosPendientes = null;
        $hayTabla = false;
        $enTabla = false;
        $tras = false; // justo después de "FIJACION ESTADOS": saltar títulos de columna

        foreach ($lineas as $i => $l) {
            if ($this->esInicioPagina($l)) {
                $enTabla = false;

                continue;
            }
            $enc = $this->encabezadoEstado($l);
            if ($enc !== null) {
                $enTabla = false;
                $s = $actual === null ? null : $segmentos[$actual];
                if ($s === null || $s['numero'] !== $enc['numero'] || $s['fecha'] !== $enc['fecha']) {
                    $juzgado = $this->juzgadoAntes($lineas, $i);
                    if ($juzgado !== null) {
                        $segmentos[] = $enc + ['juzgado' => $juzgado, 'registros' => $registrosPendientes, 'lineas' => []];
                        $actual = count($segmentos) - 1;
                        $registrosPendientes = null;
                    }
                }

                continue;
            }
            if (preg_match('/^N\S{0,2}mero\s+de\s+Registros\s*:?\s*(\d+)/iu', $l, $m)) {
                $enTabla = false;
                if ($actual === null) {
                    $registrosPendientes ??= (int) $m[1];
                } elseif ($segmentos[$actual]['registros'] === null) {
                    $segmentos[$actual]['registros'] = (int) $m[1];
                }

                continue;
            }
            if ($this->esCierre($l)) {
                $enTabla = false;

                continue;
            }
            if (preg_match('/^FIJACI[OÓ]N\s+ESTADOS$/iu', $l)) {
                $hayTabla = true;
                $enTabla = $actual !== null;
                $tras = true;

                continue;
            }
            if (! $enTabla || $l === '') {
                continue;
            }
            if ($tras && in_array($this->sinTildes(mb_strtolower($l, 'UTF-8')), self::TITULOS_COLUMNA, true)) {
                continue;
            }
            $tras = false;
            $segmentos[$actual]['lineas'][] = $l;
        }

        return $hayTabla ? $segmentos : null;
    }

    private function esInicioPagina(string $linea): bool
    {
        return (bool) preg_match('/^REP[UÚ]BLICA\s+DE\s+COLOMBIA\b/iu', $linea);
    }

    /** Pie o frase de cierre: tras ella no siguen filas hasta el próximo "FIJACION ESTADOS". */
    private function esCierre(string $linea): bool
    {
        return (bool) preg_match('/\bse\s+fija\s+el\s+presente\s+estado\b|^Generado\s+de\s+forma\s+autom|^C\S{0,2}digo\s+de\s+Verificaci/iu', $linea);
    }

    /**
     * "Estado No. N De <día>, DD De <mes> De AAAA" (también "Nro.", "N°", "No" y "Del DD De ...").
     *
     * @return array{numero: string, fecha: string}|null
     */
    private function encabezadoEstado(string $linea): ?array
    {
        if (! preg_match('/^Estado\s+N(?:o\.?|ro\.?|°|º)\s*(\d*)\s*De(?:l)?\s+(?:\p{L}+\s*,\s*)?(\d{1,2})\s+De\s+(\p{L}+)\s+De\s+(\d{4})\b/iu', $linea, $m)) {
            return null;
        }
        $mes = self::MESES[$this->sinTildes(mb_strtolower($m[3], 'UTF-8'))] ?? null;
        $dia = (int) $m[2];
        $anio = (int) $m[4];
        if ($mes === null || ! checkdate($mes, $dia, $anio)) {
            return null;
        }

        return ['numero' => $m[1], 'fecha' => sprintf('%04d-%02d-%02d', $anio, $mes, $dia)];
    }

    /**
     * La línea no vacía anterior al encabezado del estado, si no es la de "REPUBLICA ..." ni "PÚBLICO".
     *
     * @param  list<string>  $lineas
     */
    private function juzgadoAntes(array $lineas, int $i): ?string
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($lineas[$j] === '') {
                continue;
            }

            return $this->esInicioPagina($lineas[$j]) || preg_match('/^P[UÚ]BLICO$/iu', $lineas[$j]) ? null : $lineas[$j];
        }

        return null;
    }

    /**
     * Segunda pasada: filas de un estado. Una línea que empieza con un radicado (23 dígitos, o
     * con guiones/puntos) es candidata si le sigue texto de clase (letras), pegado, en la misma
     * línea o en la siguiente. La candidata abre fila:
     * - si no hay fila abierta;
     * - si la fila abierta ya tiene fecha de auto, cuando aparece una fecha de auto antes de la
     *   siguiente candidata (si no, es la anotación que siguió en una línea con un radicado);
     * - si la fila abierta aún no tiene fecha, solo cuando NO aparece una fecha antes de la
     *   siguiente candidata (si aparece, es de la fila abierta y la línea era de sus partes).
     * Las demás líneas son continuación del campo en curso (partes o anotación).
     *
     * @param  list<string>  $lineas
     * @return list<FilaEstado>
     */
    private function filas(array $lineas): array
    {
        $n = count($lineas);
        $candidatas = [];
        foreach ($lineas as $i => $l) {
            $c = $this->candidata($l, $lineas[$i + 1] ?? null);
            if ($c !== null) {
                $candidatas[$i] = $c;
            }
        }
        $indices = array_keys($candidatas);

        $filas = [];
        /** @var array{radicado: string, fecha: ?string, anotacion: list<string>}|null $abierta */
        $abierta = null;
        $cerrar = function () use (&$abierta, &$filas): void {
            if ($abierta !== null) {
                $filas[] = new FilaEstado($abierta['radicado'], $abierta['fecha'], implode(' ', $abierta['anotacion']));
                $abierta = null;
            }
        };
        $agregar = function (string $t) use (&$abierta): void {
            if ($abierta['fecha'] === null) {
                $f = $this->fechaAuto($t);
                if ($f === null) {
                    return; // clase o partes: no se guardan
                }
                [$abierta['fecha'], $t] = $f;
            }
            if ($t !== '') {
                $abierta['anotacion'][] = $t;
            }
        };

        foreach ($lineas as $i => $l) {
            if (isset($candidatas[$i])) {
                [$radicado, $resto] = $candidatas[$i];
                $k = array_search($i, $indices, true);
                $siguiente = $indices[$k + 1] ?? $n;
                $hayFecha = $this->fechaAuto($resto) !== null;
                for ($j = $i + 1; ! $hayFecha && $j < $siguiente; $j++) {
                    $hayFecha = $this->fechaAuto($lineas[$j]) !== null;
                }
                $abre = $abierta === null || ($abierta['fecha'] === null ? ! $hayFecha : $hayFecha);
                if ($abre) {
                    $cerrar();
                    $abierta = ['radicado' => $radicado, 'fecha' => null, 'anotacion' => []];
                    $agregar($resto);

                    continue;
                }
            }
            if ($abierta !== null) {
                $agregar($l);
            }
        }
        $cerrar();

        return $filas;
    }

    /** @return array{string, string}|null [radicado de 23 dígitos, resto de la línea] */
    private function candidata(string $linea, ?string $siguiente): ?array
    {
        if (! preg_match('/^(\d(?:[-.]?\d){22})(?![-.]?\d)\s*(.*)$/u', $linea, $m)) {
            return null;
        }
        $resto = $m[2];
        $clase = $resto === ''
            ? $siguiente !== null && preg_match('/^\p{L}/u', $siguiente)
            : preg_match('/^\p{L}/u', $resto);

        return $clase ? [str_replace(['-', '.'], '', $m[1]), $resto] : null;
    }

    /**
     * Primera fecha DD/MM/AAAA válida seguida de texto (la anotación). Una fecha al final de una
     * línea de partes no cuenta.
     *
     * @return array{string, string}|null [fecha 'Y-m-d', anotación que le sigue en la línea]
     */
    private function fechaAuto(string $t): ?array
    {
        if (! preg_match_all('/(?<!\d)(\d{2})\/(\d{2})\/(\d{4})(?!\d)/', $t, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($m as $f) {
            $resto = trim(substr($t, $f[0][1] + strlen($f[0][0])));
            if ($resto !== '' && checkdate((int) $f[2][0], (int) $f[1][0], (int) $f[3][0])) {
                return [sprintf('%s-%s-%s', $f[3][0], $f[2][0], $f[1][0]), $resto];
            }
        }

        return null;
    }

    private function sinTildes(string $s): string
    {
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }
}
