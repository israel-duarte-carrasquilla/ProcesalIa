<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\IncidenteFuente;
use App\Models\Instancia;
use App\Models\Revision;
use App\Recoleccion\PlanificadorRecoleccion;
use Illuminate\Console\Scheduling\Event as EventoProgramado;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class OrquestacionTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private const R200 = '05001310300120240000200';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
        $this->app->instance(ClienteCpnu::class, $this->cpnu);
        $this->app->instance(ClientePortal::class, $this->portal);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function caso(string $radicado = self::R00): Caso
    {
        $org = $this->organizacionActiva('Org '.$radicado);
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), $radicado);
        $this->cpnu->procesos[$radicado] = [CpnuFalso::nuevoProceso(1, $radicado)];
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, $radicado);

        return Caso::where('radicado_base', substr($radicado, 0, 21))->firstOrFail();
    }

    private function lote(Caso ...$casos): void
    {
        (new RecolectarLote(array_map(fn (Caso $c) => $c->id, $casos), ['cpnu', 'portal']))->handle(app(PlanificadorRecoleccion::class));
    }

    private function incidente(string $fuente): IncidenteFuente
    {
        return IncidenteFuente::create(['fuente' => $fuente, 'inicio_at' => now()->subMinutes(10)]);
    }

    // ------------------------------------------------------------------ lote

    public function test_el_lote_recolecta_ambas_fuentes_y_registra_revisiones(): void
    {
        $caso = $this->caso();

        $this->lote($caso);

        $this->assertSame(1, Instancia::count());
        $this->assertEqualsCanonicalizing(['cpnu', 'portal'], Revision::pluck('fuente')->all());
        $this->assertSame(['buscar:'.self::R00], $this->portal->llamadas);
    }

    public function test_mientras_hay_incidente_el_lote_salta_esa_fuente(): void
    {
        $caso = $this->caso();
        $this->incidente('portal');

        $this->lote($caso);

        $this->assertSame([], $this->portal->llamadas);
        $this->assertSame(['cpnu'], Revision::pluck('fuente')->all());
        $this->assertSame(1, Instancia::count());
    }

    public function test_con_ambas_fuentes_caidas_el_lote_no_hace_nada(): void
    {
        $caso = $this->caso();
        $this->incidente('cpnu');
        $this->incidente('portal');

        $this->lote($caso);

        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame([], $this->portal->llamadas);
        $this->assertSame(0, Revision::count());
    }

    public function test_un_incidente_cerrado_no_salta_la_fuente(): void
    {
        $caso = $this->caso();
        $this->incidente('portal')->update(['fin_at' => now(), 'duracion_segundos' => 600]);

        $this->lote($caso);

        $this->assertSame(['buscar:'.self::R00], $this->portal->llamadas);
    }

    public function test_las_revisiones_con_error_de_la_recoleccion_no_abren_incidentes(): void
    {
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503');

        for ($i = 0; $i < 6; $i++) {
            $this->lote($caso);
        }

        $this->assertSame(6, Revision::where('fuente', 'cpnu')->where('resultado', 'error')->count());
        $this->assertSame(0, IncidenteFuente::count());
    }

    // ------------------------------------------------------------------ lock por caso

    public function test_caso_con_lock_ocupado_se_salta_sin_error(): void
    {
        $caso = $this->caso();
        $lock = Cache::lock("recolectar-caso:{$caso->id}", 600);
        $this->assertTrue($lock->get());

        $r = app(PlanificadorRecoleccion::class)->recolectarLote([$caso->id], ['cpnu', 'portal']);

        $this->assertSame(['recolectados' => 0, 'saltados' => 1], $r);
        $this->assertSame(0, Revision::count());
        $lock->release();
    }

    public function test_dos_ejecuciones_simultaneas_no_duplican(): void
    {
        $caso = $this->caso();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        // Mientras la primera corrida consulta CPNU, arranca una segunda sobre el mismo caso.
        $interna = null;
        $cpnu = new class extends CpnuFalso
        {
            public ?\Closure $alBuscar = null;

            public function buscarPorRadicado(string $radicado23): array
            {
                if ($this->alBuscar !== null) {
                    [$f, $this->alBuscar] = [$this->alBuscar, null];
                    $f();
                }

                return parent::buscarPorRadicado($radicado23);
            }
        };
        $cpnu->procesos = $this->cpnu->procesos;
        $cpnu->detalles = $this->cpnu->detalles;
        $cpnu->actuaciones = $this->cpnu->actuaciones;
        $cpnu->alBuscar = function () use ($caso, &$interna) {
            $interna = app(PlanificadorRecoleccion::class)->recolectarLote([$caso->id], ['cpnu', 'portal']);
        };
        $this->app->instance(ClienteCpnu::class, $cpnu);

        $externa = app(PlanificadorRecoleccion::class)->recolectarLote([$caso->id], ['cpnu', 'portal']);

        $this->assertSame(['recolectados' => 0, 'saltados' => 1], $interna);
        $this->assertSame(['recolectados' => 1, 'saltados' => 0], $externa);
        $this->assertSame(1, Instancia::count());
        Event::assertDispatchedTimes(InstanciaNueva::class, 1);
        Event::assertDispatchedTimes(ActuacionNueva::class, 1);
        $this->assertSame(2, Revision::count());
        // El lock se liberó: una corrida posterior sí entra (y no crea nada nuevo).
        $this->assertSame(['recolectados' => 1, 'saltados' => 0], app(PlanificadorRecoleccion::class)->recolectarLote([$caso->id], ['cpnu', 'portal']));
        Event::assertDispatchedTimes(ActuacionNueva::class, 1);
    }

    // ------------------------------------------------------------------ cola propia y atraso

    public function test_los_lotes_van_a_la_cola_recoleccion(): void
    {
        Queue::fake();
        $this->caso();

        $this->artisan('procesalia:recolectar')->assertSuccessful();

        Queue::assertPushedOn('recoleccion', RecolectarLote::class);
        $this->assertSame('recoleccion', config('fuentes.recoleccion.cola'));
    }

    public function test_si_quedan_lotes_pendientes_de_la_corrida_anterior_no_encola_y_avisa(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        Log::spy();
        $this->caso();
        foreach ([1, 2] as $i) {
            DB::table('jobs')->insert(['queue' => 'recoleccion', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        }
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);

        $this->artisan('procesalia:recolectar')->assertSuccessful();

        Queue::assertNothingPushed();
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'pendientes') && ($ctx['pendientes'] ?? null) === 2)->once();

        DB::table('jobs')->where('queue', 'recoleccion')->delete();
        $this->artisan('procesalia:recolectar')->assertSuccessful();
        Queue::assertPushed(RecolectarLote::class, 1);
    }

    // ------------------------------------------------------------------ comando y programación

    public function test_recolectar_sin_radicado_encola_lotes_del_tamano_configurado(): void
    {
        Queue::fake();
        config(['fuentes.recoleccion.lote' => 1]);
        $a = $this->caso(self::R00);
        $b = $this->caso(self::R200);

        $this->artisan('procesalia:recolectar')->assertSuccessful();

        Queue::assertPushed(RecolectarLote::class, 2);
        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$a->id] && $j->fuentes === ['cpnu', 'portal']);
        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$b->id]);
    }

    public function test_la_recoleccion_corre_en_fin_de_semana(): void
    {
        Queue::fake();
        $this->caso();
        Carbon::setTestNow(Carbon::parse('2026-11-28 03:00', 'America/Bogota')->utc());

        $this->assertTrue($this->programado('procesalia:recolectar')->isDue($this->app));
        $this->artisan('procesalia:recolectar')->assertSuccessful();

        Queue::assertPushed(RecolectarLote::class, 1);
    }

    public function test_recolectar_con_fuente_encola_solo_esa(): void
    {
        Queue::fake();
        $this->caso();

        $this->artisan('procesalia:recolectar', ['--fuente' => 'portal'])->assertSuccessful();

        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['portal']);
    }

    public function test_recolectar_con_radicado_corre_sincrono_y_resume(): void
    {
        Queue::fake();
        $this->caso();

        $this->artisan('procesalia:recolectar', ['radicado' => substr(self::R00, 0, 21)])
            ->expectsOutputToContain('instancias nuevas: 1')
            ->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(1, Instancia::count());
        $this->assertSame(2, Revision::count());
    }

    public function test_recolectar_valida_radicado_y_fuente(): void
    {
        $this->artisan('procesalia:recolectar', ['radicado' => '12345'])->assertFailed();
        $this->artisan('procesalia:recolectar', ['radicado' => '0500131030012024000010'])->assertFailed();
        $this->artisan('procesalia:recolectar', ['--fuente' => 'otra'])->assertFailed();
        $this->artisan('procesalia:recolectar', ['radicado' => '99999999999999999999999'])
            ->expectsOutputToContain('No hay caso')
            ->assertFailed();
    }

    public function test_el_trabajo_tiene_timeout_falla_a_la_primera_excepcion_y_reintenta_solo_por_espera(): void
    {
        Carbon::setTestNow('2026-11-25 15:00:00');
        $job = new RecolectarLote([1], ['cpnu']);

        $this->assertSame(300, $job->timeout);
        $this->assertSame(1, $job->maxExceptions);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame('2026-11-25 17:00:00', $job->retryUntil()->format('Y-m-d H:i:s'));
        $this->assertGreaterThan($job->timeout, (int) config('queue.connections.database.retry_after'));
    }

    public function test_sin_puesto_libre_el_lote_se_libera_y_no_corre(): void
    {
        config(['fuentes.recoleccion.max_workers' => 1]);
        $caso = $this->caso();
        $ocupado = Cache::lock('recoleccion-worker-slot-1', 600);
        $this->assertTrue($ocupado->get());

        $job = (new RecolectarLote([$caso->id], ['cpnu', 'portal']))->withFakeQueueInteractions();
        $job->handle(app(PlanificadorRecoleccion::class));

        $job->assertReleased(60);
        $this->assertSame(0, Revision::count());
        $this->assertSame([], $this->cpnu->llamadas);
        $ocupado->release();
    }

    public function test_con_dos_puestos_toma_el_libre_y_lo_suelta_al_terminar(): void
    {
        config(['fuentes.recoleccion.max_workers' => 2]);
        $caso = $this->caso();
        $ocupado = Cache::lock('recoleccion-worker-slot-1', 600);
        $this->assertTrue($ocupado->get());

        $job = (new RecolectarLote([$caso->id], ['cpnu', 'portal']))->withFakeQueueInteractions();
        $job->handle(app(PlanificadorRecoleccion::class));

        $job->assertNotReleased();
        $this->assertSame(2, Revision::count());
        $this->assertTrue(Cache::lock('recoleccion-worker-slot-2', 10)->get(), 'el puesto 2 quedó libre');
        $ocupado->release();
    }

    public function test_programacion_de_comandos(): void
    {
        $verificar = $this->programado('procesalia:verificar-fuentes');
        $this->assertSame('* * * * *', $verificar->expression);
        $this->assertTrue($verificar->withoutOverlapping);
        $this->assertSame(2, $verificar->expiresAt);
        $this->assertSame(10, $this->programado('procesalia:recolectar')->expiresAt);
        $this->assertSame(5, $this->programado('procesalia:despachar-novedades')->expiresAt);

        $recolectar = $this->programado('procesalia:recolectar');
        $this->assertSame('0 * * * *', $recolectar->expression);
        $this->assertTrue($recolectar->withoutOverlapping);

        $despachar = $this->programado('procesalia:despachar-novedades');
        $this->assertSame('* * * * *', $despachar->expression);
        $this->assertTrue($despachar->withoutOverlapping);

        $this->assertNotNull($this->programado('procesalia:depurar-contactos'));
    }

    private function programado(string $comando): EventoProgramado
    {
        foreach ($this->app->make(Schedule::class)->events() as $e) {
            if (str_contains((string) $e->command, $comando)) {
                return $e;
            }
        }
        $this->fail("No está programado {$comando}");
    }
}
