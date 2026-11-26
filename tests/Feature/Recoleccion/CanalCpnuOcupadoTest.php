<?php

namespace Tests\Feature\Recoleccion;

use App\Recoleccion\CanalCpnu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** El canal de CPNU dice si está ocupado y desde cuándo (para /plataforma/recolector). */
class CanalCpnuOcupadoTest extends TestCase
{
    use RefreshDatabase;

    public function test_ocupado_desde_que_se_toma_hasta_que_se_suelta(): void
    {
        $this->travelTo(Carbon::parse('2026-11-26 15:00:00', 'UTC'));
        $this->assertNull(CanalCpnu::ocupadoDesde());

        $lock = CanalCpnu::tomar(330);
        $this->assertNotNull($lock);
        $this->travel(2)->minutes();
        $this->assertSame('2026-11-26 15:00:00', CanalCpnu::ocupadoDesde()?->utc()->format('Y-m-d H:i:s'));

        CanalCpnu::soltar($lock);
        $this->assertNull(CanalCpnu::ocupadoDesde());
        $this->assertNotNull($otro = CanalCpnu::tomar(330));
        CanalCpnu::soltar($otro);
    }

    public function test_si_el_worker_muere_la_marca_vence_con_el_lock(): void
    {
        $this->travelTo(Carbon::parse('2026-11-26 15:00:00', 'UTC'));
        CanalCpnu::tomar(60);

        $this->travel(61)->seconds();
        $this->assertNull(CanalCpnu::ocupadoDesde());
    }

    public function test_tomar_ocupado_no_cambia_la_hora(): void
    {
        $this->travelTo(Carbon::parse('2026-11-26 15:00:00', 'UTC'));
        $lock = CanalCpnu::tomar(330);
        $this->travel(1)->minutes();

        $this->assertNull(CanalCpnu::tomar(330));
        $this->assertSame('2026-11-26 15:00:00', CanalCpnu::ocupadoDesde()?->utc()->format('Y-m-d H:i:s'));
        CanalCpnu::soltar($lock);
    }
}
