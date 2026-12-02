<?php

namespace App\Importacion;

use InvalidArgumentException;

class LectorListado
{
    /**
     * Tabla del sistema anterior: `| # | **Chat** | Responsable | `radicado` | Juzgado |`.
     *
     * @return list<array{fila: int, grupo: string, radicado: string, juzgado_referencia: string}>
     */
    public function desdeMarkdownDeChats(string $ruta): array
    {
        $filas = [];
        foreach ($this->lineas($ruta) as $linea) {
            $linea = trim($linea);
            if (! str_starts_with($linea, '|')) {
                continue;
            }
            $celdas = array_map('trim', explode('|', trim($linea, '|')));
            if (count($celdas) < 4 || preg_match('/^\d+$/', $celdas[0]) !== 1) {
                continue; // encabezado o separador
            }

            $filas[] = [
                'fila' => (int) $celdas[0],
                'grupo' => trim(trim($celdas[1]), '*'),
                'radicado' => trim($celdas[3], " `\t"),
                'juzgado_referencia' => trim(implode(' | ', array_slice($celdas, 4))),
            ];
        }

        return $filas;
    }

    /** Nombres aceptados de la columna opcional con el código de 12 dígitos del juzgado actual. */
    public const COLUMNAS_CODIGO = ['codigo_despacho', 'cod_despacho', 'codigo_juzgado'];

    /**
     * CSV con columnas `radicado` (obligatoria), `juzgado`, `abogado_email` y `codigo_despacho`
     * (código del juzgado actual, Task 9; también `cod_despacho` o `codigo_juzgado`); separador
     * `,` o `;`.
     *
     * @return list<array{fila: int, grupo: string, radicado: string, juzgado_referencia: string, abogado_email: ?string, codigo_despacho: ?string}>
     */
    public function desdeCsv(string $ruta): array
    {
        $contenido = $this->contenido($ruta);
        $primera = strtok($contenido, "\r\n") ?: '';
        $delimitador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';

        $flujo = fopen('php://temp', 'r+');
        fwrite($flujo, $contenido);
        rewind($flujo);

        $encabezado = fgetcsv($flujo, 0, $delimitador, '"', '');
        $columnas = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $encabezado ?: []);
        $iRad = array_search('radicado', $columnas, true);
        if ($iRad === false) {
            fclose($flujo);
            throw new InvalidArgumentException('El archivo debe tener una columna "radicado".');
        }
        $iJuz = array_search('juzgado', $columnas, true);
        $iAbo = array_search('abogado_email', $columnas, true);
        $iCod = false;
        foreach (self::COLUMNAS_CODIGO as $nombre) {
            if (($iCod = array_search($nombre, $columnas, true)) !== false) {
                break;
            }
        }

        $filas = [];
        $n = 0;
        while (($r = fgetcsv($flujo, 0, $delimitador, '"', '')) !== false) {
            if ($r === [null] || implode('', array_map('trim', array_map('strval', $r))) === '') {
                continue; // línea en blanco
            }
            $n++;
            $abogado = $iAbo !== false ? trim((string) ($r[$iAbo] ?? '')) : '';
            $codigo = $iCod !== false ? trim((string) ($r[$iCod] ?? '')) : '';
            $filas[] = [
                'fila' => $n,
                'grupo' => '',
                'radicado' => trim((string) ($r[$iRad] ?? '')),
                'juzgado_referencia' => $iJuz !== false ? trim((string) ($r[$iJuz] ?? '')) : '',
                'abogado_email' => $abogado === '' ? null : $abogado,
                'codigo_despacho' => $codigo === '' ? null : $codigo,
            ];
        }
        fclose($flujo);

        return $filas;
    }

    /** @return list<string> */
    private function lineas(string $ruta): array
    {
        return preg_split('/\R/u', $this->contenido($ruta)) ?: [];
    }

    private function contenido(string $ruta): string
    {
        $c = @file_get_contents($ruta);
        if ($c === false) {
            throw new InvalidArgumentException('No se pudo leer el archivo.');
        }
        if (str_starts_with($c, "\xEF\xBB\xBF")) {
            $c = substr($c, 3);
        }
        if (! mb_check_encoding($c, 'UTF-8')) {
            $c = mb_convert_encoding($c, 'UTF-8', 'ISO-8859-1');
        }

        return $c;
    }
}
