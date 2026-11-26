<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Models\CatalogoDespacho;
use App\Presentacion\OpcionesJuzgados;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Catálogo de despachos desde la portada pública del portal (Plan 2c, Task 8): una sola página,
 * sin endpoints internos. Upsert por código; el nombre y los de departamento, entidad y
 * especialidad del portal mandan (el municipio, el distrito y el circuito vienen del archivo).
 * Lo que dejó de aparecer en la portada (solo filas de fuente portal) queda activo=false; nunca
 * se borra. Una portada con menos de fuentes.catalogo.minimo_despachos despachos, o con menos del
 * 80 % de los activos de fuente portal, no cambia nada (aviso en el log).
 */
final class ImportadorCatalogoPortal
{
    private const LOTE = 500;

    public function __construct(private readonly ClientePortal $portal) {}

    /**
     * @return array{total: int, nuevos: int, actualizados: int, inactivos: int, descartados: int}
     *
     * @throws ErrorFuente si el portal falla o la portada no sirve
     */
    public function importar(): array
    {
        $c = $this->portal->catalogo();
        $minimo = (int) config('fuentes.catalogo.minimo_despachos', 1000);
        if (count($c['despachos']) < $minimo) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'La portada trae '.count($c['despachos'])." despachos (mínimo {$minimo}); no se importa nada.", 'portal');
        }
        // Una portada a medias inactivaría cientos de despachos: por debajo del 80 % de los activos, nada.
        $activos = CatalogoDespacho::where('fuente', CatalogoDespacho::PORTAL)->where('activo', true)->count();
        $proporcion = (float) config('fuentes.catalogo.proporcion_minima', 0.8);
        if ($activos > 0 && count($c['despachos']) < $proporcion * $activos) {
            Log::warning('Catálogo del portal: la portada trae muchos menos despachos que los activos; no se importa ni se inactiva nada.', [
                'en_portada' => count($c['despachos']), 'activos' => $activos,
            ]);
            throw new ErrorFuente(ErrorFuente::FORMATO, 'La portada trae '.count($c['despachos'])." despachos, menos del 80 % de los {$activos} activos; no se importa nada.", 'portal');
        }

        $ahora = now()->startOfSecond();
        $nuevos = 0;
        $actualizados = 0;
        foreach (array_chunk($c['despachos'], self::LOTE, true) as $lote) {
            DB::transaction(function () use ($lote, $c, $ahora, &$nuevos, &$actualizados) {
                $existentes = CatalogoDespacho::whereIn('codigo', array_map('strval', array_keys($lote)))->get()->keyBy('codigo');
                $insertar = [];
                foreach ($lote as $codigo => $nombre) {
                    $codigo = (string) $codigo;
                    $columnas = CatalogoDespacho::columnasDeCodigo($codigo);
                    $datos = ['nombre' => $nombre, 'fuente' => CatalogoDespacho::PORTAL, 'activo' => true, ...$columnas];
                    // Nombres de los filtros: solo si el portal los trae (no se borra uno conocido).
                    foreach (['departamento' => 'departamentos', 'entidad' => 'entidades', 'especialidad' => 'especialidades'] as $campo => $mapa) {
                        $valor = $c[$mapa][$columnas[$campo.'_codigo']] ?? null;
                        if ($valor !== null) {
                            $datos[$campo] = $valor;
                        }
                    }
                    $fila = $existentes->get($codigo);
                    if ($fila === null) {
                        $insertar[] = ['codigo' => $codigo, 'departamento' => null, 'entidad' => null, 'especialidad' => null,
                            ...$datos, 'visto_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora];

                        continue;
                    }
                    $fila->fill($datos);
                    if ($fila->isDirty()) {
                        $actualizados++;
                    }
                    $fila->visto_at = $ahora;
                    $fila->save();
                }
                if ($insertar !== []) {
                    CatalogoDespacho::insert($insertar);
                    $nuevos += count($insertar);
                }
            });
        }

        $inactivos = CatalogoDespacho::where('fuente', CatalogoDespacho::PORTAL)
            ->where('activo', true)
            ->where(fn ($q) => $q->whereNull('visto_at')->orWhere('visto_at', '<', $ahora))
            ->update(['activo' => false, 'updated_at' => $ahora]);
        app(OpcionesJuzgados::class)->olvidar(); // listas del registro de casos

        return [
            'total' => count($c['despachos']), 'nuevos' => $nuevos, 'actualizados' => $actualizados,
            'inactivos' => $inactivos, 'descartados' => $c['descartados'],
        ];
    }
}
