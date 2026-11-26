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
use App\Models\Revision;
use App\Recoleccion\LimiteCpnu;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\SeguimientoAgotado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Producción 2026-11-25: durante incidentes y enfriamientos de CPNU los lotes se consumían sin
 * consultar CPNU. Ahora cada lote deja un lote de seguimiento con la fuente bloqueada. Datos sintéticos.
 */
class SeguimientoLotesTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R1 = '05001310300120240000100';

    private const R2 = '05001310300120240000200';

    private const R3 = '05001310300120240000300';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 15:00:00');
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

    private function caso(string $radicado): Caso
    {
        $org = $this->organizacionActiva('Org '.$radicado);
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), $radicado);

        return Caso::where('radicado_base', substr($radicado, 0, 21))->firstOrFail();
    }

    private function correr(RecolectarLote $job): RecolectarLote
    {
        $job->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        return $job;
    }

    /** @return list<RecolectarLote> */
    private function seguimientos(): array
    {
        return Queue::pushed(RecolectarLote::class)->values()->all();
    }

    public function test_un_incidente_hace_que_el_lote_corra_el_portal_y_reencole_solo_cpnu(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subMinutes(10)]);

        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu', 'portal']));

        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(['buscar:'.self::R1, 'buscar:'.self::R2], $this->portal->llamadas);
        $this->assertSame(['portal', 'portal'], Revision::pluck('fuente')->all());

        $seg = $this->seguimientos();
        $this->assertCount(1, $seg);
        $this->assertSame([$a->id, $b->id], $seg[0]->casoIds);
        $this->assertSame(['cpnu'], $seg[0]->fuentes);
        $this->assertSame('recoleccion', $seg[0]->queue);
        $this->assertTrue(now()->addMinutes(10)->equalTo($seg[0]->delay));
        $this->assertSame(now()->getTimestamp(), $seg[0]->origen);
        $this->assertTrue($seg[0]->esSeguimiento());
    }

    public function test_con_ambas_fuentes_caidas_reencola_cada_una_sin_consultar(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subMinutes(10)]);
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => now()->subMinutes(10)]);

        $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']));

        $this->assertSame(0, Revision::count());
        $this->assertEqualsCanonicalizing([['cpnu'], ['portal']], array_map(fn ($j) => $j->fuentes, $this->seguimientos()));
    }

    public function test_el_enfriamiento_de_cpnu_fija_la_espera_hasta_que_vence(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $hasta = now()->addMinutes(12)->addSeconds(30);
        Cache::put(LimiteCpnu::CLAVE, $hasta, $hasta);

        $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']));

        $this->assertSame([], $this->cpnu->llamadas);
        $seg = $this->seguimientos();
        $this->assertCount(1, $seg);
        $this->assertSame(['cpnu'], $seg[0]->fuentes);
        $this->assertSame($hasta->getTimestamp(), Carbon::instance($seg[0]->delay)->getTimestamp());
    }

    public function test_el_limite_a_mitad_del_lote_reencola_solo_los_casos_que_quedaron_sin_cpnu(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        $this->cpnu->procesos[self::R2] = new ErrorFuente(ErrorFuente::LIMITADO, 'HTTP 403');

        $this->correr(new RecolectarLote([$a->id, $b->id, $c->id], ['cpnu', 'portal']));

        // A se consultó; B recibió el 403; C ya no se le pidió a CPNU.
        $this->assertSame(['buscar:'.self::R1, 'buscar:'.self::R2], $this->cpnu->llamadas);
        $this->assertSame(3, Revision::where('fuente', 'portal')->count());
        $seg = $this->seguimientos();
        $this->assertCount(1, $seg);
        $this->assertSame([$b->id, $c->id], $seg[0]->casoIds);
        $this->assertSame(['cpnu'], $seg[0]->fuentes);
        $this->assertSame(now()->addMinutes(15)->getTimestamp(), Carbon::instance($seg[0]->delay)->getTimestamp());
    }

    public function test_no_duplica_seguimientos_del_mismo_caso_y_fuente(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subMinutes(10)]);

        $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']));
        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu', 'portal']));

        $seg = $this->seguimientos();
        $this->assertCount(2, $seg);
        $this->assertSame([$a->id], $seg[0]->casoIds);
        $this->assertSame([$b->id], $seg[1]->casoIds);
    }

    public function test_el_seguimiento_corre_solo_la_fuente_pendiente_y_puede_volver_a_reencolarse(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $incidente = IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subMinutes(10)]);
        $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']));
        $seg = $this->seguimientos()[0];

        // A los 10 min sigue caída: se reencola (el seguimiento libera su clave al correr).
        Carbon::setTestNow(now()->addMinutes(10));
        $this->correr($seg);
        $this->assertCount(2, $this->seguimientos());
        $seg2 = $this->seguimientos()[1];
        $this->assertSame($seg->origen, $seg2->origen);

        // Ya restablecida: solo CPNU.
        $incidente->update(['fin_at' => now(), 'duracion_segundos' => 1200]);
        Carbon::setTestNow(now()->addMinutes(10));
        $this->portal->llamadas = [];
        $this->correr($seg2);

        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $this->assertSame([], $this->portal->llamadas);
        $this->assertCount(2, $this->seguimientos());
        $this->assertSame(1, Revision::where('fuente', 'cpnu')->count());
    }

    public function test_el_seguimiento_salta_casos_ya_consultados_desde_el_despacho_original(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $origen = now()->subMinutes(30)->getTimestamp();
        Revision::create(['fuente' => 'cpnu', 'caso_id' => $a->id, 'inicio' => now()->subMinutes(5), 'resultado' => 'sin_cambios']);
        Revision::create(['fuente' => 'cpnu', 'caso_id' => $b->id, 'inicio' => now()->subMinutes(5), 'resultado' => 'error', 'error_tipo' => 'http']);

        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu'], $origen, now()->getTimestamp()));

        $this->assertSame(['buscar:'.self::R2], $this->cpnu->llamadas);
    }

    public function test_un_seguimiento_que_llega_antes_de_tiempo_se_libera_sin_correr(): void
    {
        $a = $this->caso(self::R1);
        $job = $this->correr(new RecolectarLote([$a->id], ['cpnu'], now()->getTimestamp(), now()->addMinutes(7)->getTimestamp()));

        $job->assertReleased(420);
        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(0, Revision::count());
    }

    public function test_a_las_6_horas_del_despacho_original_se_abandona_con_revision_omitido(): void
    {
        Queue::fake();
        Exceptions::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $origen = now()->subHours(6)->addMinutes(5)->getTimestamp();
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subHours(6)]);

        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu'], $origen, now()->getTimestamp()));

        Queue::assertNothingPushed();
        Exceptions::assertReported(fn (SeguimientoAgotado $e) => $e->fuente === 'cpnu' && $e->casos === 2);
        $revs = Revision::orderBy('caso_id')->get();
        $this->assertCount(2, $revs);
        foreach ($revs as $rev) {
            $this->assertSame('cpnu', $rev->fuente);
            $this->assertSame('error', $rev->resultado);
            $this->assertSame('omitido', $rev->error_tipo);
        }
        $this->assertSame([$a->id, $b->id], $revs->pluck('caso_id')->all());
    }

    public function test_antes_de_las_6_horas_sigue_reencolando(): void
    {
        Queue::fake();
        Exceptions::fake();
        $a = $this->caso(self::R1);
        $origen = now()->subHours(5)->getTimestamp();
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subHours(5)]);

        $this->correr(new RecolectarLote([$a->id], ['cpnu'], $origen, now()->getTimestamp()));

        Exceptions::assertNothingReported();
        $this->assertCount(1, $this->seguimientos());
        $this->assertSame(0, Revision::count());
    }

    public function test_los_seguimientos_no_cuentan_como_atraso_de_la_corrida_programada(): void
    {
        config(['queue.default' => 'database']);
        $a = $this->caso(self::R1);
        $planificador = app(PlanificadorRecoleccion::class);
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subMinutes(10)]);
        // Corre con la cola database real: el seguimiento queda en jobs con su espera.
        $planificador->recolectarLote([$a->id], ['cpnu', 'portal']);

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(0, $planificador->lotesPendientes());
        $this->assertSame(1, $planificador->seguimientosPendientes());
    }

    // ------------------------------------------------------------------ falla de la fuente sin incidente

    public function test_un_502_a_mitad_del_lote_reencola_el_caso_fallido_y_los_siguientes(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        $this->cpnu->procesos[self::R2] = new ErrorFuente(ErrorFuente::HTTP, 'CPNU respondió HTTP 502', httpStatus: 502);

        $this->correr(new RecolectarLote([$a->id, $b->id, $c->id], ['cpnu', 'portal']));

        // C ya no se le pide a CPNU; el portal sigue para todos.
        $this->assertSame(['buscar:'.self::R1, 'buscar:'.self::R2], $this->cpnu->llamadas);
        $this->assertSame(3, Revision::where('fuente', 'portal')->count());
        $revB = Revision::where('caso_id', $b->id)->where('fuente', 'cpnu')->sole();
        $this->assertSame('error', $revB->resultado);
        $this->assertSame('http', $revB->error_tipo);
        $this->assertFalse(Revision::where('caso_id', $c->id)->where('fuente', 'cpnu')->exists());

        $seg = $this->seguimientos();
        $this->assertCount(1, $seg);
        $this->assertSame([$b->id, $c->id], $seg[0]->casoIds);
        $this->assertSame(['cpnu'], $seg[0]->fuentes);
        $this->assertTrue(now()->addMinutes(10)->equalTo($seg[0]->delay));
    }

    public function test_un_timeout_tambien_reencola_el_caso_fallido_y_los_siguientes(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $this->cpnu->procesos[self::R1] = new ErrorFuente(ErrorFuente::RED, 'No se pudo conectar con CPNU: cURL error 28: Operation timed out');

        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu', 'portal']));

        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $this->assertSame('red', Revision::where('caso_id', $a->id)->where('fuente', 'cpnu')->sole()->error_tipo);
        $seg = $this->seguimientos();
        $this->assertCount(1, $seg);
        $this->assertSame([$a->id, $b->id], $seg[0]->casoIds);
        $this->assertTrue(now()->addMinutes(10)->equalTo($seg[0]->delay));
    }

    public function test_un_error_4xx_no_es_falla_de_la_fuente(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $this->cpnu->procesos[self::R1] = new ErrorFuente(ErrorFuente::HTTP, 'CPNU respondió HTTP 400', httpStatus: 400);

        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu', 'portal']));

        $this->assertSame(['buscar:'.self::R1, 'buscar:'.self::R2], $this->cpnu->llamadas);
        Queue::assertNothingPushed();
    }

    public function test_un_502_cerca_de_las_6_horas_abandona_con_revision_omitido(): void
    {
        Queue::fake();
        Exceptions::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $origen = now()->subHours(6)->addMinutes(5)->getTimestamp();
        $this->cpnu->procesos[self::R1] = new ErrorFuente(ErrorFuente::HTTP, 'CPNU respondió HTTP 502', httpStatus: 502);

        $this->correr(new RecolectarLote([$a->id, $b->id], ['cpnu'], $origen, now()->getTimestamp()));

        Queue::assertNothingPushed();
        Exceptions::assertReported(fn (SeguimientoAgotado $e) => $e->fuente === 'cpnu' && $e->casos === 2);
        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $this->assertSame(['http', 'omitido'], Revision::where('caso_id', $a->id)->orderBy('id')->pluck('error_tipo')->all());
        $this->assertSame(['omitido'], Revision::where('caso_id', $b->id)->pluck('error_tipo')->all());
    }

    // ------------------------------------------------------------------ compatibilidad y atraso

    public function test_un_lote_serializado_por_la_clase_anterior_corre_como_lote_normal(): void
    {
        $a = $this->caso(self::R1);
        // Forma del payload antes del despliegue: sin origen ni disponibleDesde.
        $viejo = 'O:23:"App\\Jobs\\RecolectarLote":3:{s:7:"casoIds";a:1:{i:0;i:'.$a->id.';}'
            .'s:7:"fuentes";a:2:{i:0;s:4:"cpnu";i:1;s:6:"portal";}s:5:"queue";s:11:"recoleccion";}';

        $job = unserialize($viejo);
        $this->assertInstanceOf(RecolectarLote::class, $job);
        $this->assertFalse($job->esSeguimiento());
        $this->assertSame(RecolectarLote::class, $job->displayName());
        $this->correr($job)->assertNotReleased();

        $this->assertEqualsCanonicalizing(['cpnu', 'portal'], Revision::where('caso_id', $a->id)->pluck('fuente')->all());
    }

    private function seguimientoEnCola(int $disponible): void
    {
        DB::table('jobs')->insert(['queue' => 'recoleccion', 'attempts' => 0, 'available_at' => $disponible, 'created_at' => now()->getTimestamp(),
            'payload' => json_encode(['displayName' => RecolectarLote::NOMBRE_SEGUIMIENTO.'cpnu'])]);
    }

    public function test_los_seguimientos_ya_disponibles_cuentan_como_atraso(): void
    {
        config(['queue.default' => 'database']);
        $planificador = app(PlanificadorRecoleccion::class);
        $this->seguimientoEnCola(now()->addMinutes(5)->getTimestamp());
        $this->assertSame(0, $planificador->lotesPendientes());

        $this->seguimientoEnCola(now()->subMinute()->getTimestamp());
        $this->assertSame(1, $planificador->lotesPendientes());
        $this->assertSame(2, $planificador->seguimientosPendientes());
    }

    public function test_la_recoleccion_completa_tras_un_incidente_no_se_apila_sobre_seguimientos_disponibles(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $this->caso(self::R1);
        $planificador = app(PlanificadorRecoleccion::class);
        $this->seguimientoEnCola(now()->getTimestamp());

        $this->assertSame(0, $planificador->despacharRecuperacion('cpnu'));
        Queue::assertNothingPushed();

        // Sin atraso sí encola (el antirrebote no se gastó en el intento omitido).
        DB::table('jobs')->delete();
        $this->assertSame(1, $planificador->despacharRecuperacion('cpnu'));
        Queue::assertPushed(RecolectarLote::class, 1);
    }
}
