<?php

namespace Tests\Feature\Recoleccion;

use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\Revision;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\ColasEstados;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Portal por radicado aparte de CPNU (Plan 2c, Task 11): los casos sin cobertura de estados van al
 * portal en lotes propios (cola 'portal'), que no toman el canal de CPNU ni los puestos de
 * recolección; el lote de CPNU (ligero) no hace el portal. Datos sintéticos.
 */
class PortalPorRadicadoTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    private const R1 = '05001310300120240000100';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 15:00:00');
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        $this->prepararEscenarioEstados();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_por_radicado_encola_cpnu_ligero_en_recoleccion_y_el_portal_en_su_cola(): void
    {
        Queue::fake();

        $this->assertSame([5, 6], ColasEstados::porRadicado([5, 6]));

        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['cpnu'] && $j->ligera && $j->casoIds === [5, 6]);
        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['portal'] && $j->proposito === RecolectarLote::PORTAL && $j->casoIds === [5, 6]);
        Queue::assertPushed(RecolectarLote::class, 2);
    }

    public function test_cada_lote_suelta_su_propia_clave(): void
    {
        Queue::fake();
        ColasEstados::porRadicado([5]);
        $portal = Queue::pushed(RecolectarLote::class)->first(fn (RecolectarLote $j) => $j->queue === 'portal');
        $portal->hecho(5); // el portal terminó; CPNU sigue en cola

        $this->assertSame([5], ColasEstados::porRadicado([5]));
        $this->assertSame(2, Queue::pushed(RecolectarLote::class)->filter(fn (RecolectarLote $j) => $j->queue === 'portal')->count());
        $this->assertSame(1, Queue::pushed(RecolectarLote::class)->filter(fn (RecolectarLote $j) => $j->queue === 'recoleccion')->count());
    }

    public function test_el_lote_de_portal_no_toma_el_canal_de_cpnu_ni_los_puestos(): void
    {
        $cpnu = new CpnuFalso;
        $portal = new PortalFalso;
        $this->app->instance(ClienteCpnu::class, $cpnu);
        $this->app->instance(ClientePortal::class, $portal);
        $caso = Caso::findOrFail($this->seguir($this->org, $this->admin, self::R1)->caso_id);
        // Canal de CPNU y el único puesto de recolección ocupados por otro lote.
        $canal = CanalCpnu::tomar(300);
        $puesto = Cache::lock(RecolectarLote::PREFIJO_PUESTO.'1', 300);
        $this->assertTrue($puesto->get());

        $lote = RecolectarLote::portal([$caso->id]);
        $lote->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        $this->assertSame(['buscar:'.self::R1], $portal->llamadas);
        $this->assertSame([], $cpnu->llamadas);
        $this->assertSame(1, Revision::where('caso_id', $caso->id)->where('fuente', 'portal')->count());
        $this->assertSame(0, Revision::where('caso_id', $caso->id)->where('fuente', 'cpnu')->count());
        $lote->assertNotReleased();
        CanalCpnu::soltar($canal);
        $puesto->release();
    }

    public function test_un_seguimiento_del_lote_de_portal_vuelve_a_la_cola_portal(): void
    {
        Queue::fake();
        $lote = RecolectarLote::portal([7]);
        app(PlanificadorRecoleccion::class)->despacharSeguimiento([7], 'portal', now()->addMinutes(10), now(), lote: $lote);

        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->esSeguimiento() && $j->fuentes === ['portal']);
    }

    public function test_el_lote_ligero_de_cpnu_no_consulta_el_portal(): void
    {
        $this->assertSame(['cpnu'], (new RecolectarLote([1], ['cpnu']))->para(RecolectarLote::CONFIRMACION)->fuentes);
        $this->assertNotContains('portal', (new RecolectarLote([1], ['cpnu']))->fuentes);
        $this->assertSame(ReconciliadorCaso::FUENTES, RecolectarLote::prioritaria([1])->fuentes); // la prioritaria sigue con las dos
    }

    // ------------------------------------------------------------------ CPNU a lo sumo una vez al día (fix C1)

    public function test_por_radicado_no_repite_cpnu_si_el_caso_ya_se_reviso_hoy_o_en_las_ultimas_20_horas(): void
    {
        Queue::fake();
        // 2026-12-02 10:00 Bogotá.
        $hoy = Caso::findOrFail($this->seguir($this->org, $this->admin, '05001310300120240000100')->caso_id);
        $hace19h = Caso::findOrFail($this->seguir($this->org, $this->admin, '05001310300120240000200')->caso_id);
        $hace21h = Caso::findOrFail($this->seguir($this->org, $this->admin, '05001310300120240000300')->caso_id);
        $conError = Caso::findOrFail($this->seguir($this->org, $this->admin, '05001310300120240000400')->caso_id);
        $rev = fn (Caso $c, $inicio, string $res = 'sin_cambios') => Revision::create(['fuente' => 'cpnu', 'caso_id' => $c->id, 'inicio' => $inicio, 'resultado' => $res, 'duracion_ms' => 1]);
        $rev($hoy, Carbon::parse('2026-12-02 00:30', 'America/Bogota'));
        $rev($hace19h, now()->subHours(19));
        $rev($hace21h, now()->subHours(21));
        $rev($conError, now()->subHour(), 'error');

        $todos = [$hoy->id, $hace19h->id, $hace21h->id, $conError->id];
        ColasEstados::porRadicado($todos);

        $cpnu = Queue::pushed(RecolectarLote::class)->filter(fn (RecolectarLote $j) => $j->queue === 'recoleccion')->flatMap(fn ($j) => $j->casoIds)->sort()->values()->all();
        $portal = Queue::pushed(RecolectarLote::class)->filter(fn (RecolectarLote $j) => $j->queue === 'portal')->flatMap(fn ($j) => $j->casoIds)->sort()->values()->all();
        $this->assertSame([$hace21h->id, $conError->id], $cpnu);
        $this->assertSame($todos, $portal); // el portal corre en cada corrida
    }

    public function test_la_verificacion_de_las_950_acepta_el_cpnu_del_dia_y_el_portal_en_la_ventana(): void
    {
        $this->assertTrue(ColasEstados::desdeCpnuDelDia(Carbon::parse('2026-12-02 08:00', 'America/Bogota')->utc())
            ->equalTo(Carbon::parse('2026-12-01 12:00', 'America/Bogota')));
        $this->assertTrue(ColasEstados::desdeCpnuDelDia(Carbon::parse('2026-12-02 22:00', 'America/Bogota')->utc())
            ->equalTo(Carbon::parse('2026-12-02 00:00', 'America/Bogota')));
    }

    // ------------------------------------------------------------------ estados primero (fix)

    private function trabajoEstados(): void
    {
        DB::table('jobs')->insert(['queue' => 'estados', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
    }

    public function test_el_lote_de_portal_cede_a_los_estados_que_esperan(): void
    {
        config(['queue.default' => 'database']);
        $portal = new PortalFalso;
        $this->app->instance(ClientePortal::class, $portal);
        $caso = Caso::findOrFail($this->seguir($this->org, $this->admin, self::R1)->caso_id);
        $this->trabajoEstados();
        Queue::fake();

        $lote = RecolectarLote::portal([$caso->id]);
        $lote->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        $this->assertSame([], $portal->llamadas);
        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$caso->id]);
        $this->assertTrue(ColasEstados::estadosEsperando());
    }

    public function test_entre_casos_el_lote_de_portal_cede_a_los_estados(): void
    {
        config(['queue.default' => 'database']);
        $portal = new PortalFalso;
        $this->app->instance(ClientePortal::class, $portal);
        $a = Caso::findOrFail($this->seguir($this->org, $this->admin, self::R1)->caso_id);
        $b = Caso::findOrFail($this->seguir($this->org, $this->admin, '05001310300120240000200')->caso_id);
        $portal->alBuscar = fn () => $this->trabajoEstados(); // llega un estado mientras corre el primero
        Queue::fake();

        RecolectarLote::portal([$a->id, $b->id])->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        $this->assertSame(['buscar:'.self::R1], $portal->llamadas);
        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$b->id]);
    }

    public function test_un_estado_viejo_o_reservado_no_frena_al_portal(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'estados', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->getTimestamp(),
            'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]); // en curso: no espera
        DB::table('jobs')->insert(['queue' => 'estados', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(11)->getTimestamp(), 'created_at' => now()->getTimestamp()]); // sin worker
        $this->assertFalse(ColasEstados::estadosEsperando());
    }
}
