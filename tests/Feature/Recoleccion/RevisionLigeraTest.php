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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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
        // El día del refresco semanal depende del id de la instancia (id % 7) y en MySQL los id no se
        // reinician entre pruebas: si justo hoy le toca, la prueba se corre un día después.
        $id = (int) Instancia::sole()->id;
        if ($id % 7 === now()->setTimezone('America/Bogota')->dayOfWeek) {
            Carbon::setTestNow(now()->addDay());
        }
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
        // Completa: detalle de más de 24 h y, aunque la ligera dejó ultima_revision_at al día, las actuaciones nuevas.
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

    // ------------------------------------------------------------------ revisión (fix I1, M2, M6)

    public function test_con_fecha_reciente_tambien_pide_las_actuaciones_nuevas_aunque_la_fecha_no_cambie(): void
    {
        $caso = $this->casoCargado();
        // Última actuación de anteayer (dentro de 3 días): un segundo auto con la misma fecha no cambia fechaUltimaActuacion.
        Instancia::query()->update(['ultima_actuacion_fecha' => '2026-11-30']);
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-11-30')];
        $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(13, 'Auto requiere', '2026-11-30', '2026-12-01');

        $this->ligera($caso);

        $this->assertSame(['buscar:'.self::R00, 'actuaciones:1'], $this->cpnu->llamadas); // sin detalle ni sujetos
        $this->assertSame([[1, 11]], $this->cpnu->actuacionesDesde); // incremental
        $this->assertTrue(Actuacion::where('cpnu_id_reg_actuacion', 13)->exists());
        $this->assertSame('ok', $this->ultimaCpnu($caso)->resultado);
    }

    public function test_con_fecha_de_hace_mas_de_3_dias_basta_la_busqueda(): void
    {
        $caso = $this->casoCargado();
        Instancia::query()->update(['ultima_actuacion_fecha' => '2026-11-28']);
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-11-28')];

        $this->ligera($caso);

        $this->assertSame(['buscar:'.self::R00], $this->cpnu->llamadas);
    }

    public function test_la_revision_ligera_sin_cambios_actualiza_ultima_revision_at(): void
    {
        $caso = $this->casoCargado();

        $this->ligera($caso);

        $this->assertTrue(Instancia::sole()->ultima_revision_at->equalTo(now()));
    }

    public function test_privado_por_detalle_negado_hace_poco_cuenta_como_sin_cambios_y_el_viejo_reintenta(): void
    {
        $caso = $this->casoCargado();
        Instancia::query()->update(['es_privado' => true, 'detalle_revisado_at' => now()->subHour()]);

        $this->ligera($caso);
        $this->assertSame(['buscar:'.self::R00], $this->cpnu->llamadas);

        $this->cpnu->llamadas = [];
        Instancia::query()->update(['detalle_revisado_at' => now()->subHours(25)]);
        $this->ligera($caso);
        $this->assertContains('detalle:1', $this->cpnu->llamadas);
    }

    public function test_sin_fecha_de_ultima_actuacion_en_cpnu_ni_guardada_basta_la_busqueda(): void
    {
        $caso = $this->casoCargado();
        Instancia::query()->update(['ultima_actuacion_fecha' => null]);
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, null)];

        $this->ligera($caso);
        $this->assertSame(['buscar:'.self::R00], $this->cpnu->llamadas);

        // CPNU ahora trae fecha: cambió.
        $this->cpnu->llamadas = [];
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-16')];
        $this->ligera($caso);
        $this->assertContains('actuaciones:1', $this->cpnu->llamadas);
    }

    public function test_con_la_busqueda_paginada_solo_pide_las_paginas_de_la_busqueda(): void
    {
        $caso = $this->casoCargado();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(2, self::R00, '2026-05-16');
        $this->cpnu->detalles[2] = CpnuFalso::nuevoDetalle(2, self::R00, '050012203000', 'TRIBUNAL SUPERIOR DE MEDELLIN SALA CIVIL');
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, ['cpnu']);
        Instancia::query()->update(['refresco_completo_at' => now()->subDays(2)]);
        $this->assertFalse(Instancia::all()->contains(fn (Instancia $i) => RefrescoSemanal::toca($i)));

        config(['fuentes.cpnu.pausa_ms' => 0, 'fuentes.cpnu.reintento_ms' => 0]);
        $proceso = fn (int $id) => ['idProceso' => $id, 'idConexion' => $id + 1000, 'llaveProceso' => self::R00, 'fechaProceso' => '2024-01-10T00:00:00',
            'fechaUltimaActuacion' => '2026-05-16T00:00:00', 'despacho' => 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'departamento' => 'ANTIOQUIA',
            'sujetosProcesales' => 'Demandante: A | Demandado: B', 'esPrivado' => false];
        Http::fake(function (Request $r) use ($proceso) {
            $pagina = str_contains($r->url(), 'pagina=2') ? 2 : 1;

            return Http::response(['procesos' => [$proceso($pagina)], 'paginacion' => ['cantidadPaginas' => 2]], 200);
        });

        app(ReconciliadorCaso::class)->recolectar($caso, new ClienteCpnu, $this->portal, ['cpnu'], ligera: true);

        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'NumeroRadicacion') && str_contains($r->url(), 'pagina=2'));
        $this->assertSame('sin_cambios', $this->ultimaCpnu($caso)->resultado);
    }

    public function test_sin_refresco_y_creada_hace_mas_de_8_dias_toca_cualquier_dia(): void
    {
        $vieja = (new Instancia)->forceFill(['id' => 10, 'refresco_completo_at' => null, 'created_at' => now()->subDays(9)]);
        $this->assertSame(7, collect(range(0, 6))->filter(fn (int $d) => RefrescoSemanal::toca($vieja, now()->addDays($d)))->count());
        $this->assertTrue(RefrescoSemanal::vencido($vieja));

        $nueva = (new Instancia)->forceFill(['id' => 10, 'refresco_completo_at' => null, 'created_at' => now()->subDays(2)]);
        $this->assertFalse(RefrescoSemanal::vencido($nueva));
    }
}
