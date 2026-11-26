<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Caso;
use App\Models\EstadoFila;
use App\Models\Publicacion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Esquema de estado_filas y columnas de estado leído en publicaciones. Datos sintéticos. */
class EstadoFilasMigracionTest extends TestCase
{
    use RefreshDatabase;

    private function fila(Publicacion $p, Caso $c, string $anotacion = 'AUTO ADMITE'): EstadoFila
    {
        return EstadoFila::create([
            'publicacion_id' => $p->id, 'caso_id' => $c->id, 'radicado' => '08001311000920260012300',
            'fecha_auto' => '2026-11-25', 'fecha_estado' => '2026-11-26', 'anotacion' => $anotacion, 'anotacion_hash' => EstadoFila::hash($anotacion),
            'asignacion' => EstadoFila::AUTOMATICA,
        ]);
    }

    public function test_llave_unica_por_publicacion_radicado_fecha_y_anotacion(): void
    {
        $p = Publicacion::create(['portal_file_entry_id' => 1, 'titulo' => 't', 'tipo' => 'estado']);
        $c = Caso::create(['radicado_base' => '080013110009202600123']);
        $this->fila($p, $c);
        $this->fila($p, $c, 'AUTO NIEGA');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->fila($p, $c);
    }

    public function test_publicacion_trae_estado_incompleto_falso_por_defecto(): void
    {
        $p = Publicacion::create(['portal_file_entry_id' => 1, 'titulo' => 't', 'tipo' => 'estado'])->refresh();
        $this->assertFalse($p->estado_incompleto);
        $this->assertNull($p->estado_leido_at);
    }

    public function test_se_puede_revertir_y_volver_a_migrar(): void
    {
        // Las 4 de estado_filas y las posteriores (que van encima).
        $posteriores = count(array_filter(glob(database_path('migrations/*.php')) ?: [], fn ($f) => basename($f) >= '2026_12_03_000005'));
        Artisan::call('migrate:rollback', ['--step' => 4 + $posteriores]);
        $this->assertFalse(Schema::hasTable('estado_filas'));
        $this->assertFalse(Schema::hasColumn('publicaciones', 'estado_incompleto'));
        $this->assertFalse(Schema::hasColumn('actuacion_publicacion', 'origen'));
        $this->assertFalse(Schema::hasColumn('despachos_portal', 'sin_formato_confirmado_at'));

        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('estado_filas'));
        $this->assertTrue(Schema::hasColumn('publicaciones', 'estado_leido_at'));
        $this->assertTrue(Schema::hasColumn('actuacion_publicacion', 'estado_fila_id'));
        $this->assertTrue(Schema::hasColumn('despachos_portal', 'sin_formato_confirmado_at'));
    }
}
