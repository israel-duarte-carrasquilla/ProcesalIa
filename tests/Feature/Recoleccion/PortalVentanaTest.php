<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\Revision;
use App\Recoleccion\ColasEstados;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Garantía de la mañana (08:00-09:50, días hábiles): los casos por radicado que aún no tienen
 * revisión del portal desde las 08:00 van a la cola 'portal-ventana', que el worker del portal
 * atiende antes que lo que sobró de la corrida de las 07:00. Datos sintéticos.
 */
class PortalVentanaTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    /** @var list<int> */
    private array $casos = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow($this->bogota('2026-12-03 07:00')); // jueves hábil
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        foreach (['05001310300120240000100', '05001310300120240000200', '05001310300120240000300'] as $r) {
            $this->seguir($org, $admin, $r);
            $this->casos[] = (int) Caso::where('radicado_base', substr($r, 0, 21))->value('id');
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bogota(string $cuando): Carbon
    {
        return Carbon::parse($cuando, 'America/Bogota')->utc();
    }

    private function portalOk(int $casoId, string $bogota): void
    {
        Revision::create(['fuente' => 'portal', 'caso_id' => $casoId, 'inicio' => $this->bogota($bogota), 'resultado' => 'sin_cambios']);
    }

    /** @return array<string, list<int>> cola => casos encolados en ella */
    private function porCola(): array
    {
        $out = [];
        foreach (Queue::pushed(RecolectarLote::class) as $l) {
            if ($l->fuentes === ['portal']) {
                $out[$l->queue] = [...($out[$l->queue] ?? []), ...$l->casoIds];
            }
        }

        return $out;
    }

    public function test_en_la_ventana_los_casos_sin_portal_desde_las_8_van_primero(): void
    {
        [$a, $b, $c] = $this->casos;
        $this->portalOk($a, '2026-12-03 07:40'); // antes de la ventana: no cuenta
        $this->portalOk($b, '2026-12-03 08:20'); // ya cubierto en la ventana
        Carbon::setTestNow($this->bogota('2026-12-03 09:01'));

        ColasEstados::portal([$a, $b, $c]);

        $this->assertSame(['portal-ventana' => [$a, $c], 'portal' => [$b]], $this->porCola());
        $this->assertSame(
            [RecolectarLote::PORTAL_VENTANA],
            Queue::pushed(RecolectarLote::class, fn ($l) => $l->queue === 'portal-ventana')->map(fn ($l) => $l->proposito)->unique()->values()->all(),
        );
    }

    public function test_un_caso_retenido_en_un_lote_viejo_de_las_7_igual_va_a_la_ventana(): void
    {
        [$a] = $this->casos;
        ColasEstados::portal([$a]); // corrida de las 07:00: su lote sigue en cola
        Carbon::setTestNow($this->bogota('2026-12-03 08:01'));

        ColasEstados::portal([$a]);

        $this->assertSame(['portal' => [$a], 'portal-ventana' => [$a]], $this->porCola());
        // Y la ventana tampoco lo duplica mientras su lote prioritario siga pendiente.
        ColasEstados::portal([$a]);
        $this->assertSame(['portal' => [$a], 'portal-ventana' => [$a]], $this->porCola());
    }

    public function test_fuera_de_la_ventana_todo_va_a_la_cola_portal(): void
    {
        foreach (['2026-12-03 07:01', '2026-12-03 09:50', '2026-12-03 12:01', '2026-12-05 08:30'] as $i => $cuando) { // 05-12: sábado
            Carbon::setTestNow($this->bogota($cuando));
            Queue::fake();
            ColasEstados::portal([$this->casos[$i % 3]]);

            $this->assertSame(['portal' => [$this->casos[$i % 3]]], $this->porCola(), $cuando);
        }
    }

    public function test_el_lote_de_la_ventana_cuenta_como_lote_del_portal(): void
    {
        $lote = RecolectarLote::portal([1], ventana: true);

        $this->assertTrue($lote->enColaPortal());
        $this->assertSame('portal-ventana', $lote->queue);
        $this->assertSame('portal-ventana', $lote->copia([1], 60)->queue);
    }
}
