<?php

namespace App\Presentacion;

use App\Dominio\Despachos\CodigoDespacho;
use App\Dominio\Despachos\ComparadorDespachos;
use App\Dominio\Despachos\PrefijoEstado;
use App\Models\CatalogoDespacho;
use Illuminate\Support\Facades\Cache;

/**
 * Opciones de las listas en cascada del registro de casos (Plan 2c, Task 9), como los filtros del
 * portal: departamento → municipio → entidad → especialidad → despacho. Cada nivel se filtra por
 * los anteriores con la estructura del código (CodigoDespacho). Solo lee catalogo_despachos con
 * activo=true. Una consulta por lista y luego caché (CACHE_SEGUNDOS); los importadores del
 * catálogo llaman olvidar() al cambiarlo.
 *
 * Nombres: los del catálogo; si falta el del municipio, se deriva del nombre del despacho
 * (PrefijoEstado::municipiosDelNombre); si no se puede, o falta otro, se muestra el código.
 */
final class OpcionesJuzgados
{
    public const CACHE_SEGUNDOS = 6 * 3600;

    /** Despachos como máximo en una respuesta (la búsqueda por texto sin filtros). */
    public const MAX_DESPACHOS = 300;

    private const CLAVE_VERSION = 'catalogo-juzgados:version';

    /** @return list<array{codigo: string, nombre: string}> */
    public function departamentos(): array
    {
        return $this->recordar('departamentos', fn () => $this->agrupado('departamento_codigo', 'departamento', [], 'Departamento'));
    }

    /** @return list<array{codigo: string, nombre: string}> */
    public function municipios(string $departamento): array
    {
        return $this->recordar("municipios:{$departamento}", fn () => $this->agrupado('municipio_codigo', 'municipio',
            ['departamento_codigo' => $departamento], 'Municipio', derivar: true));
    }

    /** @return list<array{codigo: string, nombre: string}> */
    public function entidades(string $departamento, string $municipio): array
    {
        return $this->recordar("entidades:{$departamento}:{$municipio}", fn () => $this->agrupado('entidad_codigo', 'entidad',
            ['departamento_codigo' => $departamento, 'municipio_codigo' => $municipio], 'Entidad'));
    }

    /** @return list<array{codigo: string, nombre: string}> */
    public function especialidades(string $departamento, string $municipio, string $entidad): array
    {
        return $this->recordar("especialidades:{$departamento}:{$municipio}:{$entidad}", fn () => $this->agrupado('especialidad_codigo', 'especialidad',
            ['departamento_codigo' => $departamento, 'municipio_codigo' => $municipio, 'entidad_codigo' => $entidad], 'Especialidad'));
    }

    /**
     * Despachos de los niveles dados (de izquierda a derecha, sin saltos) y, con $texto, solo los
     * que contienen todas sus palabras (sin tildes ni mayúsculas). Ordenados por código.
     *
     * @param  array{departamento?: ?string, municipio?: ?string, entidad?: ?string, especialidad?: ?string}  $niveles
     * @return list<array{codigo: string, nombre: string}>
     */
    public function despachos(array $niveles, ?string $texto = null): array
    {
        $filtros = [];
        foreach (['departamento', 'municipio', 'entidad', 'especialidad'] as $nivel) {
            if (($niveles[$nivel] ?? null) === null) {
                break;
            }
            $filtros[$nivel.'_codigo'] = $niveles[$nivel];
        }
        $todos = $this->recordar('despachos:'.implode(':', $filtros), fn () => CatalogoDespacho::query()
            ->where('activo', true)->where($filtros)->orderBy('codigo')
            ->get(['codigo', 'nombre'])
            ->map(fn (CatalogoDespacho $d) => ['codigo' => (string) $d->codigo, 'nombre' => (string) $d->nombre])
            ->all());

        $palabras = self::palabras((string) $texto);
        if ($palabras !== []) {
            $todos = array_filter($todos, function (array $d) use ($palabras) {
                $nombre = ' '.implode(' ', self::palabras($d['nombre'])).' ';
                foreach ($palabras as $p) {
                    if (! str_contains($nombre, $p)) {
                        return false;
                    }
                }

                return true;
            });
        }

        return array_slice(array_values($todos), 0, self::MAX_DESPACHOS);
    }

    /**
     * Despacho activo de ese código con el código y nombre de cada nivel (preselección desde los
     * 12 primeros dígitos del radicado), o null.
     *
     * @return ?array{codigo: string, nombre: string, departamento: array{codigo: string, nombre: string}, municipio: array{codigo: string, nombre: string}, entidad: array{codigo: string, nombre: string}, especialidad: array{codigo: string, nombre: string}}
     */
    public function despacho(string $codigo): ?array
    {
        if (! CodigoDespacho::valido($codigo)) {
            return null;
        }
        $d = CatalogoDespacho::where('activo', true)->where('codigo', $codigo)->first();
        if ($d === null) {
            return null;
        }
        $p = CodigoDespacho::partes($codigo);
        $nivel = function (string $nivel, string $etiqueta) use ($p): array {
            $lista = match ($nivel) {
                'departamento' => $this->departamentos(),
                'municipio' => $this->municipios($p['departamento']),
                'entidad' => $this->entidades($p['departamento'], $p['municipio']),
                'especialidad' => $this->especialidades($p['departamento'], $p['municipio'], $p['entidad']),
            };
            foreach ($lista as $o) {
                if ($o['codigo'] === $p[$nivel]) {
                    return $o;
                }
            }

            return ['codigo' => $p[$nivel], 'nombre' => $etiqueta.' '.$p[$nivel]];
        };

        return [
            'codigo' => (string) $d->codigo,
            'nombre' => (string) $d->nombre,
            'departamento' => $nivel('departamento', 'Departamento'),
            'municipio' => $nivel('municipio', 'Municipio'),
            'entidad' => $nivel('entidad', 'Entidad'),
            'especialidad' => $nivel('especialidad', 'Especialidad'),
        ];
    }

    /** Invalida todas las listas (los importadores del catálogo lo llaman al cambiarlo). */
    public function olvidar(): void
    {
        Cache::forever(self::CLAVE_VERSION, (int) Cache::get(self::CLAVE_VERSION, 0) + 1);
    }

    /**
     * Una opción por código del nivel, con el nombre más frecuente no vacío del catálogo (empate:
     * el menor); sin nombre, el derivado del nombre de un despacho (si $derivar) o "<Etiqueta> NN".
     * Ordenadas por nombre. Una sola consulta.
     *
     * @param  array<string, string>  $filtros
     * @return list<array{codigo: string, nombre: string}>
     */
    private function agrupado(string $columnaCodigo, string $columnaNombre, array $filtros, string $etiqueta, bool $derivar = false): array
    {
        $filas = CatalogoDespacho::query()->where('activo', true)->where($filtros)
            ->toBase()
            ->selectRaw("{$columnaCodigo} as codigo, {$columnaNombre} as nombre_nivel, count(*) as n, min(nombre) as despacho")
            ->groupBy($columnaCodigo, $columnaNombre)
            ->get();

        /** @var array<string, array{nombre: ?string, n: int, despacho: string}> $porCodigo */
        $porCodigo = [];
        foreach ($filas as $f) {
            $codigo = (string) $f->codigo;
            $nombre = trim((string) $f->nombre_nivel);
            $actual = $porCodigo[$codigo] ?? ['nombre' => null, 'n' => 0, 'despacho' => (string) $f->despacho];
            if ($nombre !== '' && ($actual['nombre'] === null || [(int) $f->n, $actual['nombre']] > [$actual['n'], $nombre])) {
                $actual = ['nombre' => $nombre, 'n' => (int) $f->n, 'despacho' => $actual['despacho']];
            }
            $porCodigo[$codigo] = $actual;
        }

        $out = [];
        foreach ($porCodigo as $codigo => $d) {
            $nombre = $d['nombre'];
            if ($nombre === null && $derivar) {
                $nombre = PrefijoEstado::municipiosDelNombre($d['despacho'])[0] ?? null;
            }
            $out[] = ['codigo' => (string) $codigo, 'nombre' => $nombre ?? $etiqueta.' '.$codigo];
        }
        usort($out, fn ($a, $b) => [self::orden($a['nombre']), $a['codigo']] <=> [self::orden($b['nombre']), $b['codigo']]);

        return $out;
    }

    private static function orden(string $nombre): string
    {
        return ComparadorDespachos::normalizar($nombre);
    }

    /** @return list<string> palabras sin tildes, en mayúsculas */
    private static function palabras(string $texto): array
    {
        return array_values(array_filter(preg_split('/[^A-Z0-9]+/', ComparadorDespachos::normalizar($texto)) ?: [], fn ($p) => $p !== ''));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $calcular
     * @return T
     */
    private function recordar(string $clave, callable $calcular): mixed
    {
        $version = (int) Cache::get(self::CLAVE_VERSION, 0);

        return Cache::remember("catalogo-juzgados:v{$version}:{$clave}", self::CACHE_SEGUNDOS, $calcular);
    }
}
