<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\Seguimiento;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Scope único de "seguimiento activo hoy (Bogotá)" que usan el planificador y el reconciliador. */
class SeguimientoActivoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_activo_hoy_respeta_desde_hasta_y_el_dia_de_bogota(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $vigente = $this->seguir($org, $admin, '05001310300120240000100');
        $futuro = $this->seguir($org, $admin, '05001310300120240000200');
        $terminado = $this->seguir($org, $admin, '05001310300120240000300');
        $terminaHoy = $this->seguir($org, $admin, '05001310300120240000400');

        // 2026-11-26 03:00 UTC = 2026-11-25 22:00 en Bogotá.
        Carbon::setTestNow('2026-11-26 03:00:00');
        Seguimiento::sinAislamiento()->whereKey($vigente->id)->update(['activo_desde' => '2026-11-01', 'activo_hasta' => null]);
        Seguimiento::sinAislamiento()->whereKey($futuro->id)->update(['activo_desde' => '2026-11-26', 'activo_hasta' => null]);
        Seguimiento::sinAislamiento()->whereKey($terminado->id)->update(['activo_desde' => '2026-11-01', 'activo_hasta' => '2026-11-24']);
        Seguimiento::sinAislamiento()->whereKey($terminaHoy->id)->update(['activo_desde' => '2026-11-01', 'activo_hasta' => '2026-11-25']);

        $ids = Seguimiento::sinAislamiento()->activoHoy()->orderBy('id')->pluck('id')->all();
        $this->assertSame([$vigente->id, $terminaHoy->id], $ids);

        $esperados = Seguimiento::sinAislamiento()->whereIn('id', $ids)->orderBy('caso_id')->pluck('caso_id')->all();
        $this->assertSame($esperados, app(PlanificadorRecoleccion::class)->casosConSeguimientoActivo());
        $this->assertSame([], app(ReconciliadorCaso::class)->radicadosSeguidos($futuro->caso));
        $this->assertSame(['05001310300120240000400'], app(ReconciliadorCaso::class)->radicadosSeguidos($terminaHoy->caso));
    }
}
