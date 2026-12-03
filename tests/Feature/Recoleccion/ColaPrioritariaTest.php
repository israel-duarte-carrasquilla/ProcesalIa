<?php

namespace Tests\Feature\Recoleccion;

use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\EstadoFila;
use App\Models\Revision;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\ColasEstados;
use App\Recoleccion\DespachadorNovedades;
use App\Recoleccion\LimiteCpnu;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\ResultadoRecoleccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Cola prioritaria (Plan 2c, Task 4): un solo canal a CPNU (lock compartido cpnu-canal) para la
 * cola prioritaria y la de recolección; la prioritaria va primero; enfriamiento y fallas valen
 * para las dos; tras reconciliar, ResolverFilaEstado. Datos sintéticos.
 */
class ColaPrioritariaTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    private const R1 = '05001310300120240000100';

    private const R2 = '05001310300120240000200';

    private const R3 = '05001310300120240000300';

    private const RAD = '08001311000920260012300';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        $this->prepararEscenarioEstados();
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
        $seg = $this->seguir($this->org, $this->admin, $radicado);

        return Caso::findOrFail($seg->caso_id);
    }

    private function correr(RecolectarLote $job): RecolectarLote
    {
        $job->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));

        return $job;
    }

    private function trabajoPrioritario(int $availableAt): void
    {
        DB::table('jobs')->insert(['queue' => 'prioritaria', 'payload' => '{}', 'attempts' => 0,
            'available_at' => $availableAt, 'created_at' => $availableAt]);
    }

    // ------------------------------------------------------------------ canal compartido

    public function test_el_lote_prioritario_toma_el_canal_cpnu_y_no_los_puestos_de_recoleccion(): void
    {
        $a = $this->caso(self::R1);
        // Un lote de recolección ocupa su puesto (sin CPNU, solo portal): la prioritaria corre igual.
        $puesto = Cache::lock(RecolectarLote::PREFIJO_PUESTO.'1', 600);
        $this->assertTrue($puesto->get());

        $job = $this->correr(RecolectarLote::prioritaria([$a->id]));

        $job->assertNotReleased();
        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $this->assertTrue(Cache::lock(CanalCpnu::LOCK, 10)->get(), 'el canal quedó libre al terminar');
        $puesto->release();
    }

    public function test_con_el_canal_ocupado_ningun_lote_le_pide_nada_a_cpnu(): void
    {
        Queue::fake();
        config(['fuentes.cpnu.espera_canal_prioritaria' => 0]);
        $a = $this->caso(self::R1);
        $canal = Cache::lock(CanalCpnu::LOCK, 600);
        $this->assertTrue($canal->get());

        $prioritario = $this->correr(RecolectarLote::prioritaria([$a->id]));
        $normal = $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']));

        $prioritario->assertReleased(RecolectarLote::ESPERA_PRIORITARIA);
        // El de recolección no se libera en bucle: se vuelve a encolar una vez (retryUntil nuevo) y termina.
        $normal->assertNotReleased();
        $copia = Queue::pushed(RecolectarLote::class)->sole();
        $this->assertSame([$a->id], $copia->casoIds);
        $this->assertTrue(now()->addSeconds(RecolectarLote::ESPERA_CEDE)->equalTo($copia->delay));
        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(0, Revision::count());
        // El puesto de recolección no quedó tomado por el lote que no corrió.
        $this->assertTrue(Cache::lock(RecolectarLote::PREFIJO_PUESTO.'1', 10)->get());
        $canal->release();
    }

    public function test_un_lote_solo_de_portal_no_necesita_el_canal(): void
    {
        $a = $this->caso(self::R1);
        $canal = Cache::lock(CanalCpnu::LOCK, 600);
        $this->assertTrue($canal->get());

        $this->correr(new RecolectarLote([$a->id], ['portal']))->assertNotReleased();

        $this->assertSame(['buscar:'.self::R1], $this->portal->llamadas);
        $canal->release();
    }

    // ------------------------------------------------------------------ la prioritaria va primero

    public function test_un_lote_de_recoleccion_no_empieza_si_hay_prioritarios_esperando(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $a = $this->caso(self::R1);
        $this->trabajoPrioritario(now()->getTimestamp());

        $job = $this->correr((new RecolectarLote([$a->id], ['cpnu', 'portal'], now()->subMinutes(3)->getTimestamp()))->para(RecolectarLote::CONFIRMACION));

        // Sin release en bucle: una copia con retraso (y retryUntil nuevo); este termina bien.
        $job->assertNotReleased();
        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame([], $this->portal->llamadas);
        $copia = Queue::pushed(RecolectarLote::class)->sole();
        $this->assertSame([$a->id], $copia->casoIds);
        $this->assertSame(RecolectarLote::CONFIRMACION, $copia->proposito);
        $this->assertSame(now()->subMinutes(3)->getTimestamp(), $copia->origen);
        $this->assertTrue(now()->addSeconds(RecolectarLote::ESPERA_CEDE)->equalTo($copia->delay));
    }

    public function test_un_prioritario_en_curso_cuenta_como_esperando_pero_no_uno_futuro(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'prioritaria', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->subMinute()->getTimestamp(),
            'available_at' => now()->subMinutes(2)->getTimestamp(), 'created_at' => now()->subMinutes(2)->getTimestamp()]);
        $this->assertTrue(CanalCpnu::prioritariaEsperando());

        DB::table('jobs')->delete();
        // Reservado hace más de 10 min: el worker murió; no frena.
        DB::table('jobs')->insert(['queue' => 'prioritaria', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->subMinutes(11)->getTimestamp(),
            'available_at' => now()->subMinutes(12)->getTimestamp(), 'created_at' => now()->subMinutes(12)->getTimestamp()]);
        $this->assertFalse(CanalCpnu::prioritariaEsperando());

        DB::table('jobs')->delete();
        // Aún no disponible (vuelve en unos segundos): el canal no queda ocioso esperándolo.
        $this->trabajoPrioritario(now()->addSeconds(5)->getTimestamp());
        $this->assertFalse(CanalCpnu::prioritariaEsperando());
    }

    public function test_el_prioritario_espera_el_canal_en_curso_en_lugar_de_liberarse(): void
    {
        config(['fuentes.cpnu.espera_canal_prioritaria' => 3]);
        Carbon::setTestNow(); // reloj real: el lock vence de verdad mientras el prioritario espera
        $a = $this->caso(self::R1);
        $canal = Cache::lock(CanalCpnu::LOCK, 1); // se vence en 1 s, dentro de la espera
        $this->assertTrue($canal->get());

        $this->correr(RecolectarLote::prioritaria([$a->id]))->assertNotReleased();

        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
    }

    public function test_un_lote_de_recoleccion_cede_el_canal_entre_casos(): void
    {
        config(['queue.default' => 'database', 'fuentes.recoleccion.lote' => 3]);
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        // Mientras corre el primer caso llega un lote prioritario.
        $this->portal->alBuscar = function (string $radicado) {
            if ($radicado === self::R1) {
                $this->trabajoPrioritario(now()->getTimestamp());
            }
        };

        $job = $this->correr(new RecolectarLote([$a->id, $b->id, $c->id], ['cpnu', 'portal'], now()->subMinutes(5)->getTimestamp()));

        $job->assertNotReleased();
        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $resto = Queue::pushed(RecolectarLote::class)->values();
        $this->assertCount(1, $resto);
        $this->assertSame([$b->id, $c->id], $resto[0]->casoIds);
        $this->assertSame(['cpnu', 'portal'], $resto[0]->fuentes);
        $this->assertSame('recoleccion', $resto[0]->queue);
        $this->assertSame(now()->subMinutes(5)->getTimestamp(), $resto[0]->origen);
        $this->assertTrue(now()->addSeconds(RecolectarLote::ESPERA_CEDE)->equalTo($resto[0]->delay));
        $this->assertTrue(Cache::lock(CanalCpnu::LOCK, 10)->get(), 'cedió el canal');
    }

    public function test_a_los_240_s_el_lote_se_detiene_y_manda_el_resto_a_otro_lote(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        // El primer caso tarda 250 s (p. ej. pausas largas tras un límite).
        $this->cpnu->antesDeBuscar = function (string $radicado) {
            if ($radicado === self::R1) {
                Carbon::setTestNow(now()->addSeconds(250));
            }
        };

        $job = $this->correr((new RecolectarLote([$a->id, $b->id, $c->id], ['cpnu']))->para(RecolectarLote::CONFIRMACION));

        $job->assertNotReleased();
        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $resto = Queue::pushed(RecolectarLote::class)->values();
        $this->assertCount(1, $resto);
        $this->assertSame([$b->id, $c->id], $resto[0]->casoIds);
        $this->assertSame(RecolectarLote::CONFIRMACION, $resto[0]->proposito);
        $this->assertTrue($resto[0]->ligera);
        $this->assertSame('recoleccion', $resto[0]->queue);
    }

    public function test_un_prioritario_viejo_sin_worker_no_frena_la_recoleccion(): void
    {
        config(['queue.default' => 'database']);
        $a = $this->caso(self::R1);
        // Disponible hace 20 min y nadie lo tomó: su worker no corre; la recolección sigue.
        $this->trabajoPrioritario(now()->subMinutes(20)->getTimestamp());
        // Y uno en espera larga (seguimiento tras un enfriamiento) tampoco frena.
        $this->trabajoPrioritario(now()->addMinutes(15)->getTimestamp());

        $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']))->assertNotReleased();

        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
    }

    public function test_la_prioritaria_no_cede_ante_otros_prioritarios(): void
    {
        config(['queue.default' => 'database']);
        $a = $this->caso(self::R1);
        $this->trabajoPrioritario(now()->getTimestamp());

        $this->correr(RecolectarLote::prioritaria([$a->id]))->assertNotReleased();

        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
    }

    // ------------------------------------------------------------------ enfriamiento y fallas

    public function test_el_enfriamiento_de_cpnu_vale_para_la_cola_prioritaria_y_deja_un_seguimiento_prioritario(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        LimiteCpnu::activar(); // p. ej. un 403 en un lote de la cola de recolección

        $this->correr(RecolectarLote::prioritaria([$a->id]));

        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(['buscar:'.self::R1], $this->portal->llamadas);
        $seg = Queue::pushed(RecolectarLote::class)->values();
        $this->assertCount(1, $seg);
        $this->assertSame([$a->id], $seg[0]->casoIds);
        $this->assertSame(['cpnu'], $seg[0]->fuentes);
        $this->assertTrue($seg[0]->prioritaria);
        $this->assertTrue($seg[0]->esSeguimiento());
        $this->assertSame('prioritaria', $seg[0]->queue);
        $this->assertTrue(LimiteCpnu::hasta()->equalTo($seg[0]->delay));
    }

    public function test_un_403_en_la_prioritaria_enfria_tambien_la_cola_de_recoleccion(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $this->cpnu->procesos[self::R1] = new ErrorFuente(ErrorFuente::LIMITADO, 'CPNU respondió HTTP 403', httpStatus: 403);

        $this->correr(RecolectarLote::prioritaria([$a->id]));
        $this->assertTrue(LimiteCpnu::activo());
        $this->correr(new RecolectarLote([$b->id], ['cpnu', 'portal']));

        $this->assertSame(['buscar:'.self::R1], $this->cpnu->llamadas);
        $colas = Queue::pushed(RecolectarLote::class)->map(fn (RecolectarLote $j) => [$j->queue, $j->casoIds, $j->fuentes])->values()->all();
        $this->assertEqualsCanonicalizing([['prioritaria', [$a->id], ['cpnu']], ['recoleccion', [$b->id], ['cpnu']]], $colas);
    }

    public function test_un_502_en_la_prioritaria_deja_un_seguimiento_prioritario_en_10_min(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $this->cpnu->procesos[self::R1] = new ErrorFuente(ErrorFuente::HTTP, 'CPNU respondió HTTP 502', httpStatus: 502);

        $this->correr(RecolectarLote::prioritaria([$a->id]));

        $seg = Queue::pushed(RecolectarLote::class)->values();
        $this->assertCount(1, $seg);
        $this->assertTrue($seg[0]->prioritaria);
        $this->assertSame('prioritaria', $seg[0]->queue);
        $this->assertSame(['cpnu'], $seg[0]->fuentes);
        $this->assertTrue(now()->addMinutes(PlanificadorRecoleccion::ESPERA_INCIDENTE_MIN)->equalTo($seg[0]->delay));
    }

    public function test_el_seguimiento_prioritario_no_se_pierde_por_un_seguimiento_normal_del_mismo_caso(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        LimiteCpnu::activar();

        $this->correr(new RecolectarLote([$a->id], ['cpnu', 'portal']));
        $this->correr(RecolectarLote::prioritaria([$a->id]));

        $this->assertEqualsCanonicalizing(['recoleccion', 'prioritaria'], Queue::pushed(RecolectarLote::class)->map(fn ($j) => $j->queue)->values()->all());
    }

    public function test_un_caso_bloqueado_por_otra_corrida_vuelve_a_la_cola_prioritaria(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $lock = Cache::lock("recolectar-caso:{$a->id}", 600);
        $this->assertTrue($lock->get());

        $this->correr(RecolectarLote::prioritaria([$a->id]));

        $otra = Queue::pushed(RecolectarLote::class)->values();
        $this->assertCount(1, $otra);
        $this->assertTrue($otra[0]->prioritaria);
        $this->assertSame([$a->id], $otra[0]->casoIds);
        $this->assertSame(['cpnu', 'portal'], $otra[0]->fuentes);
        $this->assertTrue(now()->addSeconds(RecolectarLote::ESPERA_CEDE)->equalTo($otra[0]->delay));
        $lock->release();
    }

    // ------------------------------------------------------------------ ResolverFilaEstado tras reconciliar

    /** Fila por revisar del estado de FAM9 (sin instancia aún: CPNU la trae). */
    private function filaPendiente(Caso $caso, string $fechaEstado = '2026-11-26'): EstadoFila
    {
        $pub = $this->publicacionEstadoLeida(self::PREF_FAM9.'_'.Carbon::parse($fechaEstado)->format('d-m-Y').' (1).pdf', $fechaEstado, incompleto: true);
        $this->vincularCaso($pub, $caso->id, null, 'por_revisar');

        return EstadoFila::create([
            'publicacion_id' => $pub->id, 'caso_id' => $caso->id, 'instancia_id' => null, 'radicado' => self::RAD,
            'fecha_estado' => $fechaEstado, 'fecha_auto' => '2026-11-25', 'anotacion' => 'AUTO ADMITE DEMANDA',
            'anotacion_hash' => EstadoFila::hash('AUTO ADMITE DEMANDA'), 'asignacion' => EstadoFila::POR_REVISAR,
        ]);
    }

    private function cpnuConAuto(): void
    {
        $this->cpnu->procesos[self::RAD] = [CpnuFalso::nuevoProceso(1, self::RAD, '2026-11-25')];
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::RAD, substr(self::RAD, 0, 12), self::FAM9);
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(10, 'Auto admite demanda', '2026-11-25', '2026-11-25')];
    }

    public function test_tras_reconciliar_la_prioritaria_resuelve_las_filas_pendientes_del_caso(): void
    {
        Queue::fake();
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $caso = $this->caso(self::RAD);
        $hoy = $this->filaPendiente($caso);
        $ayer = $this->filaPendiente($caso, '2026-11-25');
        $this->cpnuConAuto();

        $this->correr(RecolectarLote::prioritaria([$caso->id]));

        foreach ([$hoy, $ayer] as $f) {
            $f->refresh();
            $this->assertSame(EstadoFila::AUTOMATICA, $f->asignacion);
            $this->assertNotNull($f->confirmada_cpnu_at);
            $this->assertNotNull($f->instancia_id);
        }
        $this->assertSame(2, DB::table('actuacion_publicacion')->where('origen', 'estado_fila')->where('confianza', 'alta')->count());
    }

    public function test_sin_cpnu_no_se_resuelve_y_el_seguimiento_prioritario_lo_hace_despues(): void
    {
        Queue::fake();
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $caso = $this->caso(self::RAD);
        $fila = $this->filaPendiente($caso);
        $this->cpnu->procesos[self::RAD] = new ErrorFuente(ErrorFuente::HTTP, 'CPNU respondió HTTP 502', httpStatus: 502);

        $this->correr(RecolectarLote::prioritaria([$caso->id]));

        $this->assertSame(EstadoFila::POR_REVISAR, $fila->refresh()->asignacion);
        $seg = Queue::pushed(RecolectarLote::class)->values()->sole();

        $this->cpnuConAuto();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->correr($seg)->assertNotReleased();

        $this->assertSame(EstadoFila::AUTOMATICA, $fila->refresh()->asignacion);
    }

    public function test_filas_ya_confirmadas_o_viejas_no_se_vuelven_a_resolver(): void
    {
        Queue::fake();
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $caso = $this->caso(self::RAD);
        $vieja = $this->filaPendiente($caso, '2026-11-01');
        $this->cpnuConAuto();

        $this->correr(RecolectarLote::prioritaria([$caso->id]));

        $this->assertSame(EstadoFila::POR_REVISAR, $vieja->refresh()->asignacion);
    }

    // ------------------------------------------------------------------ lotes que fallan, tamaño y uso del canal

    public function test_un_lote_que_falla_reencola_en_5_min_los_casos_que_no_alcanzo(): void
    {
        Queue::fake();
        $lote = RecolectarLote::prioritaria([11, 12, 13]);
        $lote->hecho(11);

        $lote->failed(new \RuntimeException('timeout'));

        $copia = Queue::pushed(RecolectarLote::class)->sole();
        $this->assertSame([12, 13], $copia->casoIds);
        $this->assertTrue($copia->prioritaria);
        $this->assertSame('prioritaria', $copia->queue);
        $this->assertSame($lote->origen, $copia->origen);
        $this->assertTrue(now()->addMinutes(RecolectarLote::ESPERA_FALLA_MIN)->equalTo($copia->delay));
        $this->assertNotSame($lote->loteId, $copia->loteId);
    }

    public function test_un_lote_de_recoleccion_que_falla_tambien_se_reencola_con_su_proposito(): void
    {
        Queue::fake();
        $lote = (new RecolectarLote([21, 22], ['cpnu', 'portal']))->para(RecolectarLote::POR_RADICADO);

        $lote->failed(null);

        $copia = Queue::pushed(RecolectarLote::class)->sole();
        $this->assertSame([21, 22], $copia->casoIds);
        $this->assertSame('recoleccion', $copia->queue);
        $this->assertSame(RecolectarLote::POR_RADICADO, $copia->proposito);
    }

    public function test_un_lote_que_falla_despues_de_6_horas_se_abandona_con_revision_omitido(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $lote = new RecolectarLote([$a->id], ['cpnu', 'portal'], now()->subHours(6)->getTimestamp());

        $lote->failed(new \RuntimeException('x'));

        Queue::assertNothingPushed();
        $this->assertSame(['cpnu', 'portal'], Revision::where('caso_id', $a->id)->where('error_tipo', PlanificadorRecoleccion::OMITIDO)->orderBy('fuente')->pluck('fuente')->all());
    }

    public function test_el_lote_marca_cada_caso_hecho_para_que_una_falla_no_lo_repita(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $lote = RecolectarLote::prioritaria([$a->id, $b->id]);
        $this->correr($lote);

        $lote->failed(new \RuntimeException('falla al cerrar'));

        Queue::assertNothingPushed();
    }

    public function test_los_lotes_prioritarios_son_de_3_casos(): void
    {
        Queue::fake();
        config(['fuentes.recoleccion.lote' => 10]);

        ColasEstados::prioritaria([1, 2, 3, 4, 5, 6, 7], 99);

        $this->assertSame([[1, 2, 3], [4, 5, 6], [7]], Queue::pushed(RecolectarLote::class)->map(fn ($j) => $j->casoIds)->values()->all());
    }

    public function test_el_tiempo_en_el_canal_se_mide_por_hora_y_por_tipo_de_lote(): void
    {
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $this->cpnu->antesDeBuscar = fn () => Carbon::setTestNow(now()->addSeconds(40));

        $this->correr(RecolectarLote::prioritaria([$a->id]));
        $this->correr((new RecolectarLote([$b->id], ['cpnu', 'portal']))->para(RecolectarLote::CONFIRMACION));

        $hora = Carbon::parse('2026-11-26 15:00:00');
        $this->assertSame(40, CanalCpnu::usoEnHora($hora, CanalCpnu::OTROS));
        $this->assertSame(40, CanalCpnu::usoEnHora($hora, CanalCpnu::CONFIRMACION));
    }

    public function test_un_caso_que_siempre_falla_va_solo_y_no_frena_a_los_demas(): void
    {
        Queue::fake();
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        $malo = $a->id;
        $this->app->bind(ReconciliadorCaso::class, fn ($app) => new class($app->make(DespachadorNovedades::class), $malo) extends ReconciliadorCaso
        {
            public function __construct(DespachadorNovedades $d, private int $malo)
            {
                parent::__construct($d);
            }

            public function recolectar(Caso $caso, ClienteCpnu $cpnu, ClientePortal $portal, array $fuentes = self::FUENTES, bool $ligera = false, bool $forzarActuaciones = false, bool $revisarPagina = false): ResultadoRecoleccion
            {
                if ((int) $caso->id === $this->malo) {
                    throw new \RuntimeException('caso que rompe');
                }

                return parent::recolectar($caso, $cpnu, $portal, $fuentes, $ligera, $forzarActuaciones);
            }
        });

        // Como el worker: handle() lanza y luego se llama failed().
        $correrYFallar = function (RecolectarLote $lote): void {
            try {
                $lote->handle(app(PlanificadorRecoleccion::class));
            } catch (\RuntimeException $e) {
                $lote->failed($e);
            }
        };
        $correrYFallar(RecolectarLote::prioritaria([$a->id, $b->id, $c->id]));

        $lotes = Queue::pushed(RecolectarLote::class)->values();
        $this->assertSame([[$a->id], [$b->id, $c->id]], $lotes->map(fn ($j) => $j->casoIds)->all());
        $this->assertTrue($lotes->every(fn ($j) => $j->prioritaria));

        // El resto corre bien.
        Carbon::setTestNow(now()->addMinutes(6));
        $this->correr($lotes[1])->assertNotReleased();
        $this->assertSame(1, Revision::where('caso_id', $b->id)->where('fuente', 'cpnu')->count());
        $this->assertSame(1, Revision::where('caso_id', $c->id)->where('fuente', 'cpnu')->count());

        // El malo, solo, sigue fallando hasta el tope de 6 h: solo él se abandona.
        Carbon::setTestNow(now()->addHours(6));
        $correrYFallar($lotes[0]);
        $this->assertSame(2, Revision::where('caso_id', $a->id)->where('error_tipo', PlanificadorRecoleccion::OMITIDO)->count());
        $this->assertSame(0, Revision::whereIn('caso_id', [$b->id, $c->id])->where('error_tipo', PlanificadorRecoleccion::OMITIDO)->count());
        $this->assertCount(2, Queue::pushed(RecolectarLote::class));
    }
}
