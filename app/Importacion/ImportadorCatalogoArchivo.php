<?php

namespace App\Importacion;

use App\Dominio\Despachos\CodigoDespacho;
use App\Models\CatalogoDespacho;
use App\Presentacion\OpcionesJuzgados;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Catálogo de despachos desde el archivo del dueño (Plan 2c, Task 8), convertido a CSV (no hay
 * librería de .xlsx en el proyecto; docs/runbook.md §8.4). Columnas por nombre de encabezado
 * (sin importar tildes ni mayúsculas): TIPO, DISTRITO, CIRCUITO, DEPARTAMENTO, MUNICIPIO,
 * CODIGO DESPACHO y NOMBRE DESPACHO. Las demás (juez, dirección, teléfono, correo...) se leen
 * con la fila pero NUNCA se guardan.
 *
 * - Código que ya existe: solo completa departamento, municipio, distrito y circuito (una celda
 *   vacía no borra nada; el nombre del portal se queda).
 * - Código que falta: se agrega con fuente=archivo.
 * - Notarías (TIPO o nombre que empieza por NOTAR) y filas vacías se omiten. Un código de 11
 *   dígitos recupera el cero inicial que Excel quita.
 * - Separador coma, punto y coma o tabulador; UTF-8 (con o sin BOM) o Windows-1252.
 */
final class ImportadorCatalogoArchivo
{
    private const COMPLETA = ['departamento' => 'DEPARTAMENTO', 'municipio' => 'MUNICIPIO', 'distrito' => 'DISTRITO', 'circuito' => 'CIRCUITO'];

    /**
     * @return array{filas: int, completados: int, nuevos: int, notarias: int, invalidos: int, vacias: int}
     *
     * @throws RuntimeException si el archivo no se puede leer o le faltan columnas
     */
    public function importar(string $ruta): array
    {
        if (preg_match('/\.xlsx?$/i', $ruta) === 1) {
            throw new RuntimeException('Convierta el Excel a CSV (UTF-8) antes de importarlo: el proyecto no tiene librería para leer .xlsx (docs/runbook.md §8.4).');
        }
        if (! is_file($ruta) || ! is_readable($ruta)) {
            throw new RuntimeException("No se puede leer el archivo {$ruta}.");
        }
        $texto = (string) file_get_contents($ruta);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = (string) mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
        }
        $texto = (string) preg_replace('/^\x{FEFF}/u', '', $texto);
        // fgetcsv: respeta celdas entre comillas con saltos de línea (direcciones de varias líneas).
        $flujo = fopen('php://temp', 'r+');
        fwrite($flujo, $texto);
        rewind($flujo);
        $primera = strtok($texto, "\r\n");
        $sep = $this->separador($primera === false ? '' : $primera);
        $encabezado = fgetcsv($flujo, null, $sep, '"', '');
        $columnas = array_map(fn ($h) => self::clave((string) $h), $encabezado === false ? [] : $encabezado);
        foreach (['CODIGO DESPACHO', 'NOMBRE DESPACHO'] as $obligatoria) {
            if (! in_array($obligatoria, $columnas, true)) {
                fclose($flujo);
                throw new RuntimeException("Al archivo le falta la columna {$obligatoria}.");
            }
        }
        $indice = array_flip(array_reverse($columnas, true));

        $r = ['filas' => 0, 'completados' => 0, 'nuevos' => 0, 'notarias' => 0, 'invalidos' => 0, 'vacias' => 0];
        $ahora = now();
        $leer = fn (array $celdas, string $col) => isset($indice[$col]) ? self::limpiar((string) ($celdas[$indice[$col]] ?? '')) : '';

        DB::transaction(function () use ($flujo, $sep, $leer, $ahora, &$r) {
            while (($celdas = fgetcsv($flujo, null, $sep, '"', '')) !== false) {
                if ($celdas === [null]) {
                    continue; // línea en blanco
                }
                $r['filas']++;
                $codigoCrudo = $leer($celdas, 'CODIGO DESPACHO');
                $nombre = $leer($celdas, 'NOMBRE DESPACHO');
                $tipo = self::clave($leer($celdas, 'TIPO'));
                if ($codigoCrudo === '' && $nombre === '' && $tipo === '') {
                    $r['vacias']++;

                    continue;
                }
                if (str_starts_with($tipo, 'NOTAR') || str_starts_with(self::clave($nombre), 'NOTAR')) {
                    $r['notarias']++;

                    continue;
                }
                $codigo = CodigoDespacho::normalizar($codigoCrudo, rellenar: true);
                if ($codigo === null || $nombre === '') {
                    $r['invalidos']++;

                    continue;
                }
                $datos = [];
                foreach (self::COMPLETA as $campo => $col) {
                    $valor = $leer($celdas, $col);
                    if ($valor !== '') {
                        $datos[$campo] = mb_substr($valor, 0, 120);
                    }
                }
                $fila = CatalogoDespacho::where('codigo', $codigo)->first();
                if ($fila !== null) {
                    $fila->fill($datos);
                    if ($fila->isDirty()) {
                        $fila->save();
                        $r['completados']++;
                    }

                    continue;
                }
                CatalogoDespacho::create([
                    'codigo' => $codigo, 'nombre' => mb_substr($nombre, 0, 255), 'fuente' => CatalogoDespacho::ARCHIVO,
                    'activo' => true, 'visto_at' => $ahora, ...$datos, ...CatalogoDespacho::columnasDeCodigo($codigo),
                ]);
                $r['nuevos']++;
            }
        });
        fclose($flujo);
        app(OpcionesJuzgados::class)->olvidar(); // listas del registro de casos

        return $r;
    }

    private function separador(string $encabezado): string
    {
        $conteos = [',' => substr_count($encabezado, ','), ';' => substr_count($encabezado, ';'), "\t" => substr_count($encabezado, "\t")];
        arsort($conteos);

        return (string) array_key_first($conteos);
    }

    /** Valor de celda: espacios duros a espacios, colapsados y recortados. */
    private static function limpiar(string $valor): string
    {
        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $valor));
    }

    /** Encabezado o TIPO comparable: sin tildes, mayúsculas, espacios colapsados. */
    private static function clave(string $valor): string
    {
        $v = strtr(self::limpiar($valor), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);

        return mb_strtoupper($v, 'UTF-8');
    }
}
