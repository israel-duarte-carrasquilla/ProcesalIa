<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Revision;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\RefrescoSemanal;
use App\Recoleccion\ResultadoRecoleccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Revisión ligera diaria (Plan 2c, Task 11): una sola petición a CPNU (NumeroRadicacion) por
 * radicado; si fechaUltimaActuacion, los procesos y la marca de privado son los guardados, el caso
 * queda revisado sin más peticiones; si algo cambió, la reconciliación completa de siempre. Detalle,
 * sujetos y todas las actuaciones, una vez por semana por instancia, repartido por id. La
 * prioritaria sigue completa. Datos sintéticos.
 */
class RevisionLigeraTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 15:00:00');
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

    /** Caso con un proceso ya cargado (primera carga completa) hace 2 días; sin refresco semanal pendiente. */
    private function casoCargado(): Caso
    {
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), self::R00);
        $caso = Caso::where('radicado_base', substr(self::R00, 0, 21))->firstOrFail();
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-16')];
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto admite', '2026-05-16', '2026-05-16')];
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, ['cpnu']);
        Instancia::query()->update(['ultima_revision_at' => now()->subDays(2), 'detalle_revisado_at' => now()->subDays(2), 'refresco_completo_at' => now()->subDays(2)]);
        $this->cpnu->llamadas = [];
        $this->cpnu->actuacionesDesde = [];
        // Hoy no le toca el refresco semanal a la instancia.
        $this->assertFalse(RefrescoSemanal::toca(Instancia::sole()));

        return $caso;
    }

    private function ligera(Caso $caso): ResultadoRecoleccion
    {
        return app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, ['cpnu'], ligera: true);
    }

    private function ultimaCpnu(Caso $caso): Revision
    {
        return Revision::where('caso_id', $caso->id)->where('fuente', 'cpnu')->orderByDesc('id')->firstOrFail();
    }

    /** Día de hoy (Bogotá) en que le toca el refresco a la instancia: su id módulo 7. */
    private function irAlDiaDe(Instancia $i): void
    {
        $hoy = now()->setTimezone('America/Bogota');
        $dias = (($i->id % 7) - $hoy->dayOfWeek + 7) % 7;
        Carbon::setTestNow(now()->addDays($dias === 0 ? 7 : $dias));
    }

    public function test_un_caso_sin_cambios_hace_una_sola_peticion_y_queda_revisado(): void
    {
        $caso = $this->casoCargado();

        $this->ligera($caso);

        $this->assertSame(['buscar:'.self::R00], $this->cpnu->llamadas);
        $rev = $this->ultimaCpnu($caso);
        $this->assertSame('sin_cambios', $rev->resultado);
        $this->assertNull($rev->error_tipo);
        $this->assertSame('ligera', $rev->modo);
    }

    public function test_una_fecha_nueva_hace_la_reconciliacion_completa(): void
    {
        $caso = $this->casoCargado();
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-12-01')];
        $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(12, 'Auto fija fecha', '2026-12-01', '2026-12-01');

        $this->ligera($caso);

        $this->assertContains('actuaciones:1', $this->cpnu->llamadas);
        $this->assertSame([[1, 11]], $this->cpnu->actuacionesDesde); // solo las nuevas
        $this->assertTrue(Actuacion::where('cpnu_id_reg_actuacion', 12)->exists());
        $this->assertSame('ok', $this->ultimaCpnu($caso)->resultado);
        $this->assertSame('2026-12-01', Instancia::sole()->ultima_actuacion_fecha->format('Y-m-d'));
    }

    public function test_un_proceso_nuevo_hace_la_reconciliacion_completa(): void
    {
        $caso = $this->casoCargado();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(2, self::R00, '2026-11-30');
        $this->cpnu->detalles[2] = CpnuFalso::nuevoDetalle(2, self::R00, '050012203000', 'TRIBUNAL SUPERIOR DE MEDELLIN SALA CIVIL');

        $this->ligera($caso);

        $this->assertContains('detalle:2', $this->cpnu->llamadas);
        $this->assertSame(2, Instancia::count());
    }

    public function test_un_proceso_que_desaparece_hace_la_reconciliacion_completa(): void
    {
        $caso = $this->casoCargado();
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(3, self::R00, '2026-05-16')];
        $this->cpnu->detalles[3] = CpnuFalso::nuevoDetalle(3, self::R00, '050013103002', 'JUZGADO 002 CIVIL DEL CIRCUITO DE MEDELLIN');

        $this->ligera($caso);

        $this->assertContains('detalle:3', $this->cpnu->llamadas);
    }

    public function test_un_cambio_de_privado_hace_la_reconciliacion_completa(): void
    {
        $caso = $this->casoCargado();
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-16', privado: true)];

        $this->ligera($caso);

        $this->assertTrue(Instancia::sole()->es_privado);
    }

    public function test_el_dia_que_le_toca_el_refresco_semanal_pide_detalle_sujetos_y_todas_las_actuaciones(): void
    {
        $caso = $this->casoCargado();
        $inst = Instancia::sole();
        $this->irAlDiaDe($inst);
        // Auto registrado tarde con fecha vieja: no cambia fechaUltimaActuacion.
        array_unshift($this->cpnu->actuaciones[1], CpnuFalso::nuevaActuacion(9, 'Auto tardío', '2026-05-10', '2026-05-10'));

        $this->ligera($caso);

        $this->assertSame(['buscar:'.self::R00, 'detalle:1', 'sujetos:1', 'actuaciones:1'], $this->cpnu->llamadas);
        $this->assertSame([[1, null]], $this->cpnu->actuacionesDesde); // todas, no hasta la última conocida
        $this->assertTrue(Actuacion::where('cpnu_id_reg_actuacion', 9)->exists());
        $this->assertTrue($inst->fresh()->refresco_completo_at->equalTo(now()));

        // El mismo día otra vez: ya no.
        $this->cpnu->llamadas = [];
        $this->ligera($caso);
        $this->assertSame(['buscar:'.self::R00], $this->cpnu->llamadas);
    }

    public function test_el_refresco_semanal_toca_a_cerca_de_un_septimo_de_las_instancias_cada_dia(): void
    {
        $hace = now()->subDay();
        $inst = collect(range(1, 700))->map(fn (int $id) => (new Instancia)->forceFill(['id' => $id, 'refresco_completo_at' => $hace]));

        $porDia = [];
        for ($d = 0; $d < 7; $d++) {
            $dia = now()->addDays($d);
            $porDia[] = $inst->filter(fn (Instancia $i) => RefrescoSemanal::toca($i, $dia))->count();
        }

        $this->assertSame([100, 100, 100, 100, 100, 100, 100], $porDia);
    }

    public function test_sin_refresco_previo_espera_su_dia_y_uno_atrasado_se_pone_al_dia(): void
    {
        $nunca = (new Instancia)->forceFill(['id' => 10, 'refresco_completo_at' => null]);
        $dias = collect(range(0, 6))->filter(fn (int $d) => RefrescoSemanal::toca($nunca, now()->addDays($d)))->count();
        $this->assertSame(1, $dias); // no todas el día del despliegue

        $atrasada = (new Instancia)->forceFill(['id' => 10, 'refresco_completo_at' => now()->subDays(9)]);
        $this->assertSame(7, collect(range(0, 6))->filter(fn (int $d) => RefrescoSemanal::toca($atrasada, now()->addDays($d)))->count());
    }

    public function test_un_lote_de_confirmacion_es_ligero_y_el_prioritario_sigue_completo(): void
    {
        $caso = $this->casoCargado();

        $confirmacion = (new RecolectarLote([$caso->id], ['cpnu']))->para(RecolectarLote::CONFIRMACION);
        $this->assertTrue($confirmacion->ligera);
        $confirmacion->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));
        $this->assertSame(['buscar:'.self::R00], $this->cpnu->llamadas);

        $this->cpnu->llamadas = [];
        $prioritario = RecolectarLote::prioritaria([$caso->id]);
        $this->assertFalse($prioritario->ligera);
        $prioritario->withFakeQueueInteractions()->handle(app(PlanificadorRecoleccion::class));
        // Completa: detalle y actuaciones de más de 24 h se piden como siempre.
        $this->assertContains('detalle:1', $this->cpnu->llamadas);
        $this->assertContains('actuaciones:1', $this->cpnu->llamadas);
        $this->assertNull($this->ultimaCpnu($caso)->modo);
    }

    public function test_la_copia_de_un_lote_ligero_sigue_ligera(): void
    {
        $lote = (new RecolectarLote([1, 2], ['cpnu']))->para(RecolectarLote::POR_RADICADO);
        $this->assertTrue($lote->ligera);
        $this->assertTrue($lote->copia([2], 30)->ligera);
    }
}
