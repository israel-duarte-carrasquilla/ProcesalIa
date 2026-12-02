<?php

namespace App\Models;

use App\Dominio\Despachos\CodigoDespacho;
use Illuminate\Database\Eloquent\Model;

/**
 * Despacho judicial del catálogo (Plan 2c, Task 8), por código de 12 dígitos. Dato público
 * compartido (sin organizacion_id). fuente: portal|archivo|cpnu (la última que aportó el nombre).
 */
class CatalogoDespacho extends Model
{
    public const PORTAL = 'portal';

    public const ARCHIVO = 'archivo';

    public const CPNU = 'cpnu';

    protected $table = 'catalogo_despachos';

    protected $fillable = [
        'codigo', 'nombre',
        'departamento_codigo', 'departamento',
        'municipio_codigo', 'municipio',
        'entidad_codigo', 'entidad',
        'especialidad_codigo', 'especialidad',
        'numero', 'distrito', 'circuito', 'fuente', 'visto_at', 'activo',
    ];

    /**
     * Columnas de código derivadas del código de 12 dígitos.
     *
     * @return array{departamento_codigo: string, municipio_codigo: string, entidad_codigo: string, especialidad_codigo: string, numero: string}
     */
    public static function columnasDeCodigo(string $codigo): array
    {
        $p = CodigoDespacho::partes($codigo);

        return [
            'departamento_codigo' => $p['departamento'],
            'municipio_codigo' => $p['municipio'],
            'entidad_codigo' => $p['entidad'],
            'especialidad_codigo' => $p['especialidad'],
            'numero' => $p['numero'],
        ];
    }

    protected function casts(): array
    {
        return [
            'visto_at' => 'datetime',
            'activo' => 'boolean',
        ];
    }
}
