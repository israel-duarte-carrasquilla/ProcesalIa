<?php

namespace App\Recoleccion;

use App\Dominio\Despachos\CodigoDespacho;
use App\Models\CatalogoDespacho;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Presentacion\OpcionesJuzgados;

/**
 * CPNU completa el catálogo de despachos (Plan 2c, Task 8): una instancia con código real (no
 * provisional, 12 dígitos) y nombre de despacho agrega el código al catálogo si falta, con
 * fuente=cpnu. Nunca pisa un código que ya está. Barato: cada código se consulta una vez por
 * objeto (una recolección), y solo con un exists y, si falta, un insert.
 */
final class EnriquecedorCatalogo
{
    /** @var array<string, true> */
    private array $vistos = [];

    public function desdeInstancia(Instancia $instancia): void
    {
        $codigo = (string) $instancia->cod_despacho;
        $nombre = DespachoPortal::normalizarNombre($instancia->despacho_nombre);
        if ($instancia->cod_despacho_provisional || ! CodigoDespacho::valido($codigo) || $nombre === '' || isset($this->vistos[$codigo])) {
            return;
        }
        $this->vistos[$codigo] = true;
        if (CatalogoDespacho::where('codigo', $codigo)->exists()) {
            return;
        }
        $ahora = now();
        $insertados = CatalogoDespacho::insertOrIgnore([
            'codigo' => $codigo, 'nombre' => mb_substr($nombre, 0, 255), 'fuente' => CatalogoDespacho::CPNU,
            'activo' => true, 'visto_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora,
            ...CatalogoDespacho::columnasDeCodigo($codigo),
        ]);
        if ($insertados > 0) {
            app(OpcionesJuzgados::class)->olvidar(); // listas del registro de casos
        }
    }
}
