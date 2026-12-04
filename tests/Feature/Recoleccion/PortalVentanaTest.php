<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\Revision;
use App\Recoleccion\ColasEstados;
use App\Recoleccion\PlanificadorRecoleccion;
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

    public function test_si_el_portal_se_corta_en_la_ventana_ese_caso_se_reintenta_en_la_cola_de_la_ventana(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:21'));
        $portal = new PortalFalso;
        $portal->resultados['05001310300120240000100'] = new ErrorFuente(ErrorFuente::RED, 'cURL error 28: timeout', 'portal');
        $this->app->instance(ClientePortal::class, $portal);

        RecolectarLote::portal($this->casos, ventana: true)->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        // Los demás casos del lote siguen (una búsqueda lenta no es el portal caído).
        $this->assertCount(3, $portal->llamadas);
        // Solo el caso cortado se reintenta a los 5 min (09:26): dentro de la ventana, en su cola.
        Queue::assertPushedOn('portal-ventana', RecolectarLote::class, fn (RecolectarLote $j) => $j->esSeguimiento()
            && $j->casoIds === [$this->casos[0]] && $j->disponibleDesde === $this->bogota('2026-12-03 09:26')->getTimestamp());
        Queue::assertPushed(RecolectarLote::class, 1);
    }

    public function test_el_reintento_que_vuelve_a_cortarse_no_se_reintenta_otra_vez(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:26'));
        $portal = new PortalFalso;
        $portal->resultados['05001310300120240000100'] = new ErrorFuente(ErrorFuente::RED, 'cURL error 28: timeout', 'portal');
        $this->app->instance(ClientePortal::class, $portal);
        $seg = new RecolectarLote([$this->casos[0]], ['portal'], $this->bogota('2026-12-03 09:21')->getTimestamp(), now()->getTimestamp());
        $seg->onQueue('portal-ventana');

        $seg->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        $this->assertCount(1, $portal->llamadas);
        Queue::assertNothingPushed();
    }

    public function test_un_error_que_no_es_de_la_fuente_no_se_reintenta(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:21'));
        $portal = new PortalFalso;
        $portal->resultados['05001310300120240000100'] = new ErrorFuente(ErrorFuente::FORMATO, 'respuesta inesperada', 'portal');
        $this->app->instance(ClientePortal::class, $portal);

        RecolectarLote::portal([$this->casos[0]], ventana: true)->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        Queue::assertNothingPushed();
    }

    public function test_el_reintento_que_cae_despues_de_las_0950_va_a_la_cola_portal(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:45'));
        $lote = RecolectarLote::portal([7], ventana: true);
        $plan = app(PlanificadorRecoleccion::class);

        $plan->despacharSeguimiento([7], 'portal', now()->addMinutes(4), now(), lote: $lote); // 09:49
        $plan->despacharSeguimiento([8], 'portal', now()->addMinutes(10), now(), lote: $lote); // 09:55

        Queue::assertPushedOn('portal-ventana', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [7]);
        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [8]);
    }

    private function cortar(string ...$radicados): PortalFalso
    {
        $portal = new PortalFalso;
        foreach ($radicados as $r) {
            $portal->resultados[$r] = new ErrorFuente(ErrorFuente::RED, 'cURL error 28: timeout', 'portal');
        }
        $this->app->instance(ClientePortal::class, $portal);

        return $portal;
    }

    public function test_el_reintento_de_un_lote_prioritario_va_a_la_cola_del_portal_y_no_a_la_prioritaria(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:21'));
        $this->cortar('05001310300120240000100');
        $this->app->instance(ClienteCpnu::class, new CpnuFalso);

        app(PlanificadorRecoleccion::class)->recolectarLote([$this->casos[0]], ['cpnu', 'portal'], prioritaria: true);

        Queue::assertPushedOn('portal-ventana', RecolectarLote::class, fn (RecolectarLote $j) => $j->esSeguimiento()
            && $j->fuentes === ['portal'] && ! $j->prioritaria && $j->casoIds === [$this->casos[0]]);
        Queue::assertPushed(RecolectarLote::class, 1);
    }

    public function test_fuera_de_la_ventana_el_reintento_va_a_la_cola_portal_a_los_5_minutos(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 12:10'));
        $this->cortar('05001310300120240000100');

        RecolectarLote::portal([$this->casos[0]])->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$this->casos[0]]
            && $j->disponibleDesde === $this->bogota('2026-12-03 12:15')->getTimestamp());
        Queue::assertPushed(RecolectarLote::class, 1);
    }

    public function test_un_corte_a_las_0945_se_reintenta_antes_de_las_0948(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:45'));
        $this->cortar('05001310300120240000100');

        RecolectarLote::portal([$this->casos[0]], ventana: true)->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        Queue::assertPushedOn('portal-ventana', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$this->casos[0]]
            && $j->disponibleDesde === $this->bogota('2026-12-03 09:48')->getTimestamp());
    }

    public function test_con_un_segundo_corte_en_el_lote_el_portal_se_trata_como_con_falla(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 09:21'));
        $portal = $this->cortar('05001310300120240000100', '05001310300120240000200');
        [$a, $b, $c] = $this->casos;

        RecolectarLote::portal($this->casos, ventana: true)->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        // El tercero ya no se busca: el portal queda como con falla en este lote.
        $this->assertCount(2, $portal->llamadas);
        // El primero, su reintento a los 5 min; el segundo y el tercero, al seguimiento del incidente (10 min).
        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$a]
            && $j->disponibleDesde === $this->bogota('2026-12-03 09:26')->getTimestamp());
        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$b, $c]
            && $j->disponibleDesde === $this->bogota('2026-12-03 09:31')->getTimestamp());
        Queue::assertPushed(RecolectarLote::class, 2);
    }

    public function test_un_4xx_no_se_reintenta_y_un_5xx_si(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 12:10'));
        $portal = new PortalFalso;
        $portal->resultados['05001310300120240000100'] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 404', 'portal', httpStatus: 404);
        $portal->resultados['05001310300120240000200'] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal', httpStatus: 503);
        $this->app->instance(ClientePortal::class, $portal);

        RecolectarLote::portal([$this->casos[0], $this->casos[1]])->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$this->casos[1]]);
        Queue::assertPushed(RecolectarLote::class, 1);
    }

    public function test_si_el_reintento_pasaria_del_tope_de_6_horas_se_omite_sin_abandono(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-03 15:58'));
        $this->cortar('05001310300120240000100');
        $origen = $this->bogota('2026-12-03 10:00'); // tope: 16:00; el reintento caería a las 16:03

        app(PlanificadorRecoleccion::class)->recolectarLote([$this->casos[0]], ['portal'], $origen);

        Queue::assertNothingPushed();
        $this->assertSame(0, Revision::where('error_tipo', PlanificadorRecoleccion::OMITIDO)->count());
    }
}
