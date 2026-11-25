<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Caso;
use App\Models\Revision;
use App\Recoleccion\DespachadorNovedades;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** procesalia:depurar-recoleccion: borra bitácora vieja y novedades ya despachadas. Datos sintéticos. */
class DepurarRecoleccionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function revision(Caso $caso, string $inicio): int
    {
        return Revision::create([
            'fuente' => 'cpnu', 'caso_id' => $caso->id, 'inicio' => $inicio, 'duracion_ms' => 10, 'resultado' => 'sin_cambios',
        ])->id;
    }

    private function novedad(?string $despachada, int $intentos = 1): int
    {
        return (int) DB::table('novedades_pendientes')->insertGetId([
            'tipo' => \App\Events\InstanciaNueva::class,
            'payload' => '{"instanciaId":1}',
            'created_at' => '2026-09-01 00:00:00',
            'despachada_at' => $despachada,
            'intentos' => $intentos,
        ]);
    }

    public function test_borra_revisiones_viejas_y_novedades_despachadas_hace_mas_de_30_dias(): void
    {
        Carbon::setTestNow('2026-11-25 12:00:00');
        $caso = Caso::create(['radicado_base' => '050013103001202400001']);
        $vieja = $this->revision($caso, '2026-10-26 11:59:00');
        $reciente = $this->revision($caso, '2026-10-26 12:01:00');

        $despachadaVieja = $this->novedad('2026-10-25 11:00:00');
        $despachadaReciente = $this->novedad('2026-11-20 11:00:00');
        $pendiente = $this->novedad(null, 2);
        $agotada = $this->novedad(null, DespachadorNovedades::MAX_INTENTOS);

        $this->artisan('procesalia:depurar-recoleccion')->assertSuccessful();

        $this->assertSame([$reciente], Revision::pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            [$despachadaReciente, $pendiente, $agotada],
            DB::table('novedades_pendientes')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
        $this->assertNotContains($vieja, Revision::pluck('id')->all());
        $this->assertNotContains($despachadaVieja, DB::table('novedades_pendientes')->pluck('id')->all());
    }

    public function test_respeta_los_dias_configurados_y_borra_por_tandas(): void
    {
        Carbon::setTestNow('2026-11-25 12:00:00');
        config(['fuentes.retencion.revisiones_dias' => 7]);
        $caso = Caso::create(['radicado_base' => '050013103001202400001']);
        for ($i = 0; $i < 25; $i++) {
            $this->revision($caso, '2026-11-10 10:00:00');
        }
        $this->revision($caso, '2026-11-20 10:00:00');

        $this->artisan('procesalia:depurar-recoleccion', ['--tanda' => 10])
            ->expectsOutputToContain('Revisiones borradas: 25')
            ->assertSuccessful();

        $this->assertSame(1, Revision::count());
    }

    public function test_esta_programado_a_diario(): void
    {
        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'procesalia:depurar-recoleccion'));

        $this->assertNotNull($evento);
        // Después del respaldo de las 08:30 UTC (docs/runbook.md).
        $this->assertSame('15 9 * * *', $evento->expression);
    }
}
