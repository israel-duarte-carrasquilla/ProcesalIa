<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Caso;
use App\Models\Instancia;
use App\Recoleccion\RefrescoSemanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Migración 2026_12_07_000001 (revisión de la Task 11): siembra instancias.refresco_completo_at de las
 * instancias existentes repartido por id, para que el día del despliegue no esté vencida ninguna (la
 * puesta al día refrescaría toda la cartera) y a cada una le toque su propio día de la semana.
 * Datos sintéticos.
 */
class RefrescoSemanalMigracionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_las_instancias_existentes_no_quedan_vencidas_y_se_reparten_en_la_semana(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        // Antes de la migración: instancias viejas (creadas hace un año).
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_07_000001_revision_ligera_y_refresco_semanal.php']);
        $caso = Caso::create(['radicado_base' => '050013103001202400001']);
        $filas = [];
        for ($id = 1; $id <= 700; $id++) {
            $filas[] = ['id' => $id, 'caso_id' => $caso->id, 'radicado' => '05001310300120240000100', 'cod_despacho' => sprintf('P%011d', $id),
                'cpnu_id_proceso' => (string) $id, 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()];
        }
        foreach (array_chunk($filas, 100) as $parte) {
            DB::table('instancias')->insert($parte);
        }

        Artisan::call('migrate');

        $todas = Instancia::all();
        $this->assertSame(0, $todas->whereNull('refresco_completo_at')->count());
        $this->assertSame(0, $todas->filter(fn (Instancia $i) => RefrescoSemanal::vencido($i))->count());
        $this->assertSame([], RefrescoSemanal::casosVencidos([$caso->id]));
        // Hoy toca 1/7; y el primer día en que toca cada una (antes de refrescarse) se reparte en la semana.
        $this->assertSame(100, $todas->filter(fn (Instancia $i) => RefrescoSemanal::toca($i))->count());
        $primerDia = [];
        foreach ($todas as $i) {
            for ($d = 0; $d < 7 && ! RefrescoSemanal::toca($i, now()->addDays($d)); $d++);
            $primerDia[$d] = ($primerDia[$d] ?? 0) + 1;
        }
        ksort($primerDia);
        $this->assertSame([100, 100, 100, 100, 100, 100, 100], array_values($primerDia));
        $this->assertSame(range(0, 6), array_keys($primerDia));
    }
}
