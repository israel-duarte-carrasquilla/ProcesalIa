<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\DocumentoCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Fuentes\Cpnu\ProcesoPrivadoCpnu;
use App\Fuentes\Cpnu\SujetoCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Revision;
use App\Models\Sujeto;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\ResultadoRecoleccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class ReconciliadorCasoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private const R03 = '05001310300120240000103';

    private const JUZGADO = 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN';

    private const TRIBUNAL = 'TRIBUNAL SUPERIOR DE MEDELLIN SALA CIVIL';

    private const EVENTOS = [InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class];

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake(self::EVENTOS);
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
    }

    private function caso(string ...$radicados): Caso
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        foreach ($radicados ?: [self::R00] as $r) {
            $this->seguir($org, $admin, $r);
        }

        return Caso::where('radicado_base', substr(($radicados ?: [self::R00])[0], 0, 21))->firstOrFail();
    }

    private function correr(Caso $caso, array $fuentes = ['cpnu', 'portal']): ResultadoRecoleccion
    {
        return app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, $fuentes);
    }

    private function procesoSimple(int $id = 1, string $radicado = self::R00, string $cod = '050013103001', ?string $fechaUltima = '2026-05-16', string $despacho = self::JUZGADO): void
    {
        $this->cpnu->procesos[$radicado][] = CpnuFalso::nuevoProceso($id, $radicado, $fechaUltima);
        $this->cpnu->detalles[$id] = CpnuFalso::nuevoDetalle($id, $radicado, $cod, $despacho);
    }

    /** Juzgado para R00 y tribunal para R03. */
    private function dosInstancias(): Caso
    {
        $caso = $this->caso(self::R00, self::R03);
        $this->procesoSimple(1, self::R00, '050013103001');
        $this->procesoSimple(2, self::R03, '050012203000', '2026-05-16', self::TRIBUNAL);

        return $caso;
    }

    private function viejaRevision(): void
    {
        Instancia::query()->update(['ultima_revision_at' => now()->subHours(25), 'detalle_revisado_at' => now()->subHours(25)]);
    }

    private function pivote(int $fileEntryId, ?Caso $caso = null): object
    {
        $q = DB::table('caso_publicacion')->where('publicacion_id', Publicacion::where('portal_file_entry_id', $fileEntryId)->value('id'));
        if ($caso !== null) {
            $q->where('caso_id', $caso->id);
        }

        return $q->first() ?? $this->fail("Sin caso_publicacion para {$fileEntryId}");
    }

    private function ultimaRevision(string $fuente): Revision
    {
        return Revision::where('fuente', $fuente)->latest('id')->firstOrFail();
    }

    // ------------------------------------------------------------------ CPNU

    public function test_radicado_con_dos_procesos_crea_dos_instancias(): void
    {
        $caso = $this->caso();
        $this->procesoSimple(1, self::R00, '050013103001');
        $this->procesoSimple(2, self::R00, '050012203000');
        $this->cpnu->sujetos[1] = [new SujetoCpnu(501, 'Demandante', false, null, 'José  Pérez')];

        $r = $this->correr($caso);

        $this->assertSame(2, $r->nuevasInstancias);
        $this->assertSame(2, Instancia::count());
        $this->assertEqualsCanonicalizing(['050013103001', '050012203000'], Instancia::pluck('cod_despacho')->all());
        $this->assertSame('1', Instancia::where('cod_despacho', '050013103001')->value('cpnu_id_proceso'));
        $this->assertSame('JOSE PEREZ', Sujeto::first()->nombre_normalizado);
        Event::assertDispatchedTimes(InstanciaNueva::class, 2);
    }

    public function test_dos_autos_del_mismo_dia_son_dos_actuaciones_y_dos_eventos(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            CpnuFalso::nuevaActuacion(12, 'Auto Requiere', '2026-05-14', '2026-05-16'),
        ];

        $r = $this->correr($caso);

        $this->assertSame(2, $r->nuevasActuaciones);
        $this->assertSame(2, Actuacion::count());
        Event::assertDispatchedTimes(ActuacionNueva::class, 2);
        Event::assertDispatched(ActuacionNueva::class, fn ($e) => $e->esFijacionEstado === false);
        $this->assertNotNull(Actuacion::first()->vista_primera_vez_at);
    }

    public function test_actuacion_nueva_indica_si_es_fijacion_estado(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(12, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19')];

        $this->correr($caso);

        Event::assertDispatched(ActuacionNueva::class, fn ($e) => $e->esFijacionEstado === true);
    }

    public function test_segunda_corrida_identica_no_crea_ni_emite_nada(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            CpnuFalso::nuevaActuacion(12, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ];
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(101, 'ESTADO 047 juzgado 001_19-05-2026.pdf', '2026-05-18 09:17', self::JUZGADO.' Proceso '.self::R00),
        ];
        $this->correr($caso);
        Event::fake(self::EVENTOS);

        $r = $this->correr($caso);

        Event::assertNothingDispatched();
        $this->assertSame(0, $r->totalNuevos());
        $this->assertSame(1, Instancia::count());
        $this->assertSame(2, Actuacion::count());
        $this->assertSame(1, Publicacion::count());
        $this->assertSame(1, DB::table('caso_publicacion')->count());
        $this->assertCount(1, $this->cpnu->llamadasDe('actuaciones'));
        $this->assertCount(1, $this->cpnu->llamadasDe('detalle'));
        $this->assertSame('sin_cambios', $this->ultimaRevision('cpnu')->resultado);
        $this->assertSame('sin_cambios', $this->ultimaRevision('portal')->resultado);
        $this->assertSame(0, DB::table('novedades_pendientes')->whereNull('despachada_at')->count());
    }

    public function test_segunda_corrida_por_el_camino_de_24_horas_y_del_portal_no_duplica_eventos(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->sujetos[1] = [new SujetoCpnu(501, 'Demandante', false, null, 'Ana')];
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16', null, null, true)];
        $this->cpnu->documentos[11] = [new DocumentoCpnu(9001, 'AutoOrdena.pdf', null, 'PDF', '2026-05-16')];
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(101, 'ESTADO 047 juzgado 001_19-05-2026.pdf', '2026-05-18 09:17', self::JUZGADO.' '.self::R00),
            PortalFalso::resultado(102, 'AutoOrdena.pdf', '2026-05-18 09:17', self::JUZGADO.' '.self::R00),
        ];
        $this->correr($caso);
        $novedades = DB::table('novedades_pendientes')->count();
        Event::fake(self::EVENTOS);

        $this->travel(25)->hours();
        $this->correr($caso);

        $this->assertCount(2, $this->cpnu->llamadasDe('actuaciones'));
        $this->assertCount(2, $this->cpnu->llamadasDe('sujetos'));
        $this->assertCount(2, $this->portal->llamadasDe('buscar'));
        Event::assertNothingDispatched();
        $this->assertSame($novedades, DB::table('novedades_pendientes')->count());
        $this->assertSame(1, Sujeto::count());
        $this->assertSame(1, Documento::count());
        $this->assertSame(2, Publicacion::count());
    }

    public function test_pide_actuaciones_otra_vez_si_cambia_la_fecha_o_pasaron_24_horas(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        $this->correr($caso);

        $this->viejaRevision();
        $this->correr($caso);
        $this->assertCount(2, $this->cpnu->llamadasDe('actuaciones'));
        $this->assertCount(2, $this->cpnu->llamadasDe('sujetos'));

        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-20')];
        $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(13, 'Auto Admite', '2026-05-20', '2026-05-20');
        $r = $this->correr($caso);
        $this->assertCount(3, $this->cpnu->llamadasDe('actuaciones'));
        $this->assertSame(1, $r->nuevasActuaciones);
        $this->assertSame('2026-05-20', Instancia::first()->ultima_actuacion_fecha->format('Y-m-d'));
    }

    public function test_sin_encontrar_la_conocida_no_emite_eventos_por_las_ya_conocidas(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        $this->correr($caso);
        Event::fake([ActuacionNueva::class]);

        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-20')];
        $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(13, 'Auto Admite', '2026-05-20', '2026-05-20');
        $this->cpnu->noEncontrarConocido = true;
        $r = $this->correr($caso);

        Event::assertDispatchedTimes(ActuacionNueva::class, 1);
        Event::assertDispatched(ActuacionNueva::class, fn ($e) => $e->actuacionId === Actuacion::where('cpnu_id_reg_actuacion', 13)->value('id'));
        $this->assertSame(2, Actuacion::count());
        $this->assertSame(1, $r->nuevasActuaciones);
        $this->assertNotEmpty($r->avisos['cpnu'] ?? []);
        $this->assertStringContainsString('conocida', (string) $this->ultimaRevision('cpnu')->error_mensaje);
    }

    public function test_cpnu_vacio_marca_solo_portal_el_caso_sin_crear_instancia(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(205, 'Auto '.self::R00.'.pdf', '2026-05-18 09:17'),
        ];

        $r = $this->correr($caso);

        $this->assertSame([self::R00], $r->soloPortal);
        $this->assertTrue($caso->fresh()->solo_portal);
        $this->assertSame(0, Instancia::count());
        $piv = $this->pivote(205, $caso);
        $this->assertNull($piv->instancia_id);
        $this->assertSame('por_revisar', $piv->asignacion);

        $this->procesoSimple();
        $this->correr($caso);
        $this->assertFalse($caso->fresh()->solo_portal);
        $this->assertSame(1, Instancia::count());
    }

    public function test_cpnu_vacio_marca_solo_portal_la_instancia_existente_y_se_desmarca_al_volver(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->correr($caso);

        $this->cpnu->procesos = [];
        $this->correr($caso);
        $this->assertTrue(Instancia::first()->solo_portal);

        $this->procesoSimple();
        $this->correr($caso);
        $this->assertFalse(Instancia::first()->solo_portal);
    }

    public function test_caso_solo_portal_hereda_la_fecha_del_estado_del_mismo_lote(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(601, 'ESTADO 047 juzgado 001_19-05-2026.pdf', '2026-05-18 09:17', self::R00),
            PortalFalso::resultado(602, 'AutoOrdena.pdf', '2026-05-18 09:17', 'Rad '.self::R00),
        ];

        $this->correr($caso);

        $this->assertSame('2026-05-19', Publicacion::where('portal_file_entry_id', 602)->first()->fecha_fijacion?->format('Y-m-d'));
        $this->assertNotNull($caso->fresh()->fijacion_recalculada_at);
    }

    public function test_error_de_cpnu_guarda_lo_del_portal_y_registra_la_revision(): void
    {
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00] = new ErrorFuente(ErrorFuente::RED, 'timeout');
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(206, 'ESTADO 047 juzgado_19-05-2026.pdf', '2026-05-18 09:17', self::R00),
        ];

        $r = $this->correr($caso);

        $this->assertSame(1, Publicacion::count());
        $this->assertNotEmpty($r->errores['cpnu']);
        $this->assertSame([], $r->soloPortal);
        $this->assertFalse($caso->fresh()->solo_portal);
        $rev = Revision::where('fuente', 'cpnu')->firstOrFail();
        $this->assertSame('error', $rev->resultado);
        $this->assertSame('red', $rev->error_tipo);
        $this->assertStringContainsString('timeout', $rev->error_mensaje);
        $this->assertNotNull($rev->duracion_ms);
        $this->assertSame('ok', Revision::where('fuente', 'portal')->value('resultado'));
        $p = Publicacion::first();
        $this->assertSame('estado', $p->tipo);
        $this->assertSame('047', $p->numero_estado);
        $this->assertSame('2026-05-19', $p->fecha_fijacion->format('Y-m-d'));
        $this->assertSame('2026-05-18 14:17', $p->subida_at->format('Y-m-d H:i')); // UTC
    }

    public function test_error_del_portal_no_borra_lo_de_cpnu(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->portal->resultados[self::R00] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');

        $this->correr($caso);

        $this->assertSame(1, Instancia::count());
        $this->assertSame('error', Revision::where('fuente', 'portal')->value('resultado'));
        $this->assertSame('ok', Revision::where('fuente', 'cpnu')->value('resultado'));
    }

    public function test_excepcion_inesperada_se_reporta_como_interno_y_sigue_con_lo_demas(): void
    {
        Exceptions::fake();
        $caso = $this->caso(self::R00, self::R03);
        $this->cpnu->procesos[self::R00] = new RuntimeException('fallo raro');
        $this->procesoSimple(2, self::R03, '050012203000', '2026-05-16', self::TRIBUNAL);
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(207, 'Auto.pdf', '2026-05-18 09:17')];

        $r = $this->correr($caso);

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'fallo raro');
        $this->assertSame(1, Instancia::count()); // R03 sí se procesó
        $this->assertSame(1, Publicacion::count()); // el portal también
        $rev = $this->ultimaRevision('cpnu');
        $this->assertSame('error', $rev->resultado);
        $this->assertSame('interno', $rev->error_tipo);
        $this->assertSame('interno', $r->errores['cpnu'][0]['tipo']);
        Event::assertDispatchedTimes(InstanciaNueva::class, 1);
    }

    public function test_solo_las_fuentes_pedidas(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();

        $this->correr($caso, ['portal']);

        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(0, Revision::where('fuente', 'cpnu')->count());
        $this->assertSame(1, Revision::where('fuente', 'portal')->count());
    }

    public function test_detalle_sin_cod_despacho_no_crea_instancia_y_es_falla_secundaria(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00, null);

        $r = $this->correr($caso);

        $this->assertSame(0, Instancia::count());
        $this->assertSame('formato', $r->secundarios['cpnu'][0]['tipo']);
        $this->assertSame([], $r->errores['cpnu'] ?? []);
        $rev = $this->ultimaRevision('cpnu');
        $this->assertSame('sin_cambios', $rev->resultado);
        $this->assertSame('secundario', $rev->error_tipo);
        $this->assertStringContainsString('codDespachoCompleto', $rev->error_mensaje);
    }

    public function test_proceso_privado_no_pide_sujetos_ni_actuaciones(): void
    {
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-16', true)];
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];

        $this->correr($caso);

        $this->assertTrue(Instancia::first()->es_privado);
        $this->assertSame([], $this->cpnu->llamadasDe('sujetos'));
        $this->assertSame([], $this->cpnu->llamadasDe('actuaciones'));
        $this->assertSame(0, Actuacion::count());
    }

    // --- Portal: artículos de contenido web (producción 2026-11-25) ---

    public function test_busqueda_mixta_del_portal_guarda_documentos_y_contenidos_web_sin_pedir_pdf_de_estos(): void
    {
        config(['fuentes.portal.pausa_ms' => 0, 'fuentes.portal.reintento_ms' => 0]);
        $caso = $this->caso();
        Http::fake([
            '*/web/publicaciones-procesales/search?q=*' => Http::response(file_get_contents(base_path('tests/Fixtures/portal/busqueda_mixta.html')), 200),
            '*/c/document_library/find_file_entry*' => Http::response(file_get_contents(base_path('tests/Fixtures/portal/vista.html')), 200),
            '*' => Http::response('inesperada', 500),
        ]);
        $portal = app(ClientePortal::class);

        $r = app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $portal, ['portal']);

        $this->assertSame([], $r->errores['portal'] ?? []);
        $this->assertSame([], $r->secundarios['portal'] ?? []);
        $this->assertSame(8, Publicacion::count());
        $this->assertSame(8, $r->nuevasPublicaciones);
        $this->assertSame(8, DB::table('caso_publicacion')->where('caso_id', $caso->id)->count());

        $contenidos = Publicacion::whereNotNull('portal_asset_entry_id')->orderBy('portal_asset_entry_id')->get();
        $this->assertSame([283215901, 283215902], $contenidos->pluck('portal_asset_entry_id')->map(fn ($v) => (int) $v)->all());
        foreach ($contenidos as $c) {
            $this->assertNull($c->portal_file_entry_id);
            $this->assertNull($c->url_pdf);
            $this->assertStringContainsString('_assetEntryId='.$c->portal_asset_entry_id, $c->url_vista);
            $this->assertSame('pedro ficticio gomez', $c->subida_por);
            $this->assertNotNull($c->subida_at);
        }
        $this->assertSame('AVISO TUTELA 2026-00123 VINCULA A TERCEROS INDETERMINADOS', $contenidos[0]->titulo);
        $this->assertStringContainsString('informa la acción de tutela', $contenidos[0]->extracto);
        $this->assertSame(6, Publicacion::whereNotNull('url_pdf')->count());

        // Segunda corrida: nada nuevo, y nunca se pide la vista de un contenido web.
        $this->travel(7)->hours();
        $r2 = app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $portal, ['portal']);

        $this->assertSame(0, $r2->nuevasPublicaciones);
        $this->assertSame(8, Publicacion::count());
        $this->assertSame([], $r2->secundarios['portal'] ?? []);
        Http::assertNotSent(fn (HttpRequest $q) => str_contains($q->url(), 'assetEntryId'));
        // 2 búsquedas + 6 vistas de documentos (solo en la primera corrida).
        Http::assertSentCount(8);
    }

    // --- Procesos privados (producción 2026-11-25) ---

    private const RFAM = '08001311000120240000100';

    private const FAMILIA = 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA';

    /** Como lo da la búsqueda real: esPrivado, fechas nulas, cantFilas -1 y despacho con espacios. */
    private function procesoPrivado(int $id = 900101, string $radicado = self::RFAM): ProcesoCpnu
    {
        return ProcesoCpnu::desdeArray([
            'idProceso' => $id, 'idConexion' => 260, 'llaveProceso' => $radicado, 'fechaProceso' => null,
            'fechaUltimaActuacion' => null, 'despacho' => 'JUZGADO 001 DE FAMILIA  DE BARRANQUILLA ',
            'departamento' => 'ATLÁNTICO', 'sujetosProcesales' => '', 'esPrivado' => true, 'cantFilas' => -1,
        ]);
    }

    public function test_proceso_privado_crea_la_instancia_con_los_datos_de_la_busqueda_sin_pedir_detalle(): void
    {
        config(['fuentes.cpnu.pausa_ms' => 0, 'fuentes.cpnu.reintento_ms' => 0]);
        $caso = $this->caso(self::RFAM);
        Http::fake([
            '*/Procesos/Consulta/NumeroRadicacion*' => Http::response(file_get_contents(base_path('tests/Fixtures/cpnu/busqueda_privado.json')), 200),
            '*/Proceso/Detalle/*' => Http::response(file_get_contents(base_path('tests/Fixtures/cpnu/detalle_privado_404.json')), 404),
            '*' => Http::response('{}', 200),
        ]);

        $r = app(ReconciliadorCaso::class)->recolectar($caso, app(ClienteCpnu::class), $this->portal, ['cpnu']);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (HttpRequest $q) => str_contains($q->url(), '/Proceso/'));
        $i = Instancia::sole();
        $this->assertSame('900101', $i->cpnu_id_proceso);
        $this->assertSame(self::RFAM, $i->radicado);
        $this->assertSame(self::FAMILIA, $i->despacho_nombre);
        $this->assertTrue($i->es_privado);
        $this->assertSame('080013110001', $i->cod_despacho);
        $this->assertTrue($i->cod_despacho_provisional);
        $this->assertSame(1, $r->nuevasInstancias);
        $this->assertSame([], $r->secundarios['cpnu'] ?? []);
        $this->assertSame('ok', $this->ultimaRevision('cpnu')->resultado);
    }

    public function test_publicacion_del_portal_se_asigna_a_la_instancia_privada(): void
    {
        $caso = $this->caso(self::RFAM);
        $this->cpnu->procesos[self::RFAM] = [$this->procesoPrivado()];
        $this->portal->resultados[self::RFAM] = [PortalFalso::resultado(7001, 'AUTO 08001311000120240000100', '2026-11-18 13:48', 'Juzgado 001 de Familia de Barranquilla - auto que admite')];

        $this->correr($caso);

        $this->assertSame([], $this->cpnu->llamadasDe('detalle'));
        $this->assertSame([], $this->cpnu->llamadasDe('sujetos'));
        $this->assertSame([], $this->cpnu->llamadasDe('actuaciones'));
        $pivote = $this->pivote(7001);
        $this->assertSame(Instancia::sole()->id, (int) $pivote->instancia_id);
        $this->assertSame('automatica', $pivote->asignacion);
    }

    public function test_detalle_posterior_con_otro_despacho_corrige_el_codigo_provisional(): void
    {
        $caso = $this->caso(self::RFAM);
        $this->cpnu->procesos[self::RFAM] = [$this->procesoPrivado()];
        $this->correr($caso);
        $this->assertTrue(Instancia::sole()->cod_despacho_provisional);

        // El proceso se volvió público y ahora lo conoce otro juzgado (se trasladó).
        $this->cpnu->procesos[self::RFAM] = [CpnuFalso::nuevoProceso(900101, self::RFAM)];
        $this->cpnu->detalles[900101] = CpnuFalso::nuevoDetalle(900101, self::RFAM, '080013110005', 'JUZGADO 005 DE FAMILIA DE BARRANQUILLA');
        $r = $this->correr($caso);

        $i = Instancia::sole();
        $this->assertSame('080013110005', $i->cod_despacho);
        $this->assertFalse($i->cod_despacho_provisional);
        $this->assertFalse($i->es_privado);
        $this->assertSame('JUZGADO 005 DE FAMILIA DE BARRANQUILLA', $i->despacho_nombre);
        $this->assertSame(0, $r->nuevasInstancias);
        $this->assertStringContainsString('080013110005', implode(' ', $r->avisos['cpnu'] ?? []));
    }

    public function test_detalle_posterior_con_el_mismo_despacho_confirma_el_codigo(): void
    {
        $caso = $this->caso(self::RFAM);
        $this->cpnu->procesos[self::RFAM] = [$this->procesoPrivado()];
        $this->correr($caso);

        $this->cpnu->procesos[self::RFAM] = [CpnuFalso::nuevoProceso(900101, self::RFAM)];
        $this->cpnu->detalles[900101] = CpnuFalso::nuevoDetalle(900101, self::RFAM, '080013110001', self::FAMILIA);
        $this->correr($caso);

        $i = Instancia::sole();
        $this->assertSame('080013110001', $i->cod_despacho);
        $this->assertFalse($i->cod_despacho_provisional);
    }

    /** @return array<string, array{cod: string, provisional: bool, privado: bool}> por cpnu_id_proceso */
    private function instanciasPorProceso(): array
    {
        return Instancia::orderBy('cpnu_id_proceso')->get()->mapWithKeys(fn (Instancia $i) => [
            $i->cpnu_id_proceso => ['cod' => trim($i->cod_despacho), 'provisional' => $i->cod_despacho_provisional, 'privado' => $i->es_privado],
        ])->all();
    }

    public function test_dos_procesos_privados_del_mismo_radicado_son_dos_instancias_estables(): void
    {
        $caso = $this->caso(self::RFAM);
        $this->cpnu->procesos[self::RFAM] = [$this->procesoPrivado(900101), $this->procesoPrivado(900102)];

        $this->correr($caso);
        $primera = $this->instanciasPorProceso();
        $ids = Instancia::orderBy('id')->pluck('id', 'cpnu_id_proceso')->all();
        $r2 = $this->correr($caso);

        $this->assertSame([
            '900101' => ['cod' => '080013110001', 'provisional' => true, 'privado' => true],
            '900102' => ['cod' => 'P900102', 'provisional' => true, 'privado' => true],
        ], $primera);
        $this->assertSame($primera, $this->instanciasPorProceso());
        $this->assertSame($ids, Instancia::orderBy('id')->pluck('id', 'cpnu_id_proceso')->all());
        $this->assertSame(0, $r2->nuevasInstancias);
        $this->assertSame([], $r2->errores['cpnu'] ?? []);
    }

    /** @return list<array{0: bool}> */
    public static function ordenPublicoPrivado(): array
    {
        return ['público primero' => [true], 'privado primero' => [false]];
    }

    #[DataProvider('ordenPublicoPrivado')]
    public function test_privado_y_juzgado_publico_con_el_codigo_del_prefijo_son_dos_instancias(bool $publicoPrimero): void
    {
        $caso = $this->caso(self::RFAM);
        $publico = CpnuFalso::nuevoProceso(900201, self::RFAM);
        $privado = $this->procesoPrivado(900202);
        $this->cpnu->procesos[self::RFAM] = $publicoPrimero ? [$publico, $privado] : [$privado, $publico];
        $this->cpnu->detalles[900201] = CpnuFalso::nuevoDetalle(900201, self::RFAM, '080013110001', self::FAMILIA);

        $this->correr($caso);
        $primera = $this->instanciasPorProceso();
        $r2 = $this->correr($caso);

        $this->assertCount(2, $primera);
        $this->assertSame(['cod' => '080013110001', 'provisional' => false, 'privado' => false], $primera['900201']);
        $this->assertTrue($primera['900202']['privado']);
        $this->assertTrue($primera['900202']['provisional']);
        $this->assertNotSame('080013110001', $primera['900202']['cod']);
        $this->assertSame($primera, $this->instanciasPorProceso());
        $this->assertSame(0, $r2->nuevasInstancias);
        $this->assertSame([], $r2->errores['cpnu'] ?? []);
    }

    public function test_correccion_por_detalle_posterior_no_choca_con_otra_instancia(): void
    {
        $caso = $this->caso(self::RFAM);
        $this->cpnu->procesos[self::RFAM] = [$this->procesoPrivado(900101), $this->procesoPrivado(900102)];
        $this->correr($caso);

        // El segundo se vuelve público y su Detalle da el código que ya tiene el primero (provisional).
        $this->cpnu->procesos[self::RFAM] = [$this->procesoPrivado(900101), CpnuFalso::nuevoProceso(900102, self::RFAM)];
        $this->cpnu->detalles[900102] = CpnuFalso::nuevoDetalle(900102, self::RFAM, '080013110001', self::FAMILIA);
        $this->correr($caso);
        $primera = $this->instanciasPorProceso();
        $r2 = $this->correr($caso);

        $this->assertCount(2, $primera);
        $this->assertSame('080013110001', $primera['900102']['cod']);
        $this->assertFalse($primera['900102']['provisional']);
        $this->assertFalse($primera['900102']['privado']);
        $this->assertSame(['cod' => 'P900101', 'provisional' => true, 'privado' => true], $primera['900101']);
        $this->assertSame($primera, $this->instanciasPorProceso());
        $this->assertSame([], $r2->errores['cpnu'] ?? []);
    }

    public function test_detalle_404_proceso_privado_sin_marca_de_privado_se_trata_como_privado(): void
    {
        $caso = $this->caso(self::RFAM);
        $p = ProcesoCpnu::desdeArray(['esPrivado' => false] + [
            'idProceso' => 900101, 'idConexion' => 260, 'llaveProceso' => self::RFAM, 'fechaProceso' => '2024-03-01T00:00:00',
            'fechaUltimaActuacion' => '2026-11-18T00:00:00', 'despacho' => self::FAMILIA.' ', 'departamento' => 'ATLÁNTICO',
            'sujetosProcesales' => 'Demandante: A', 'cantFilas' => 3,
        ]);
        $this->cpnu->procesos[self::RFAM] = [$p];
        $this->cpnu->detalleError[900101] = new ProcesoPrivadoCpnu('CPNU respondió HTTP 404 en /Proceso/Detalle/900101: No se puede ver el detalle de un proceso privado');

        $r = $this->correr($caso);

        $i = Instancia::sole();
        $this->assertTrue($i->es_privado);
        $this->assertSame('080013110001', $i->cod_despacho);
        $this->assertTrue($i->cod_despacho_provisional);
        $this->assertSame(self::FAMILIA, $i->despacho_nombre);
        $this->assertSame([], $this->cpnu->llamadasDe('sujetos'));
        $this->assertSame([], $this->cpnu->llamadasDe('actuaciones'));
        $this->assertSame([], $r->errores['cpnu'] ?? []);
        $this->assertStringContainsString('privado', implode(' ', $r->avisos['cpnu'] ?? []));
        $rev = $this->ultimaRevision('cpnu');
        $this->assertSame('ok', $rev->resultado);
        $this->assertSame('aviso', $rev->error_tipo);

        // El Detalle negado no se vuelve a pedir en cada corrida (sí a las 24 h).
        $this->correr($caso);
        $this->assertCount(1, $this->cpnu->llamadasDe('detalle'));
        $this->assertSame(1, Instancia::count());
    }

    public function test_textos_largos_de_las_fuentes_se_truncan_al_largo_de_la_columna(): void
    {
        $caso = $this->caso();
        $largo = str_repeat('Ñ', 400);
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00)];
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00, '050013103001', $largo);
        $this->cpnu->sujetos[1] = [new SujetoCpnu(501, $largo, false, $largo, $largo)];
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, $largo, '2026-05-14', '2026-05-16', null, null, true)];
        $this->cpnu->documentos[11] = [new DocumentoCpnu(9001, $largo, $largo, $largo, null)];
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(208, $largo, '2026-05-18 09:17', null, $largo)];

        $this->correr($caso);

        $this->assertSame(255, mb_strlen(Actuacion::first()->nombre));
        $this->assertSame(255, mb_strlen(Sujeto::first()->nombre));
        $this->assertSame(255, mb_strlen(Sujeto::first()->tipo_sujeto));
        $this->assertSame(255, mb_strlen(Sujeto::first()->identificacion_fuente));
        $this->assertSame(255, mb_strlen(Documento::first()->nombre));
        $this->assertSame(255, mb_strlen(Documento::first()->descripcion));
        $this->assertSame(255, mb_strlen(Documento::first()->tipo));
        $this->assertSame(255, mb_strlen(Instancia::first()->despacho_nombre));
        $this->assertSame(255, mb_strlen(Publicacion::first()->subida_por));
        $this->assertSame(255, mb_strlen(Publicacion::first()->titulo));
    }

    // ------------------------------------------------------------------ documentos

    public function test_documentos_de_cpnu_se_guardan_y_vinculan_con_la_providencia_del_portal(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true)];
        $this->cpnu->documentos[11] = [new DocumentoCpnu(9001, 'Auto_Requiere.PDF', 'Auto', 'PDF', '2026-06-02')];
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(301, 'ESTADO 050 juzgado 001_04-06-2026.pdf', '2026-06-03 08:05', self::JUZGADO.' Estado '.self::R00),
            PortalFalso::resultado(302, 'Auto  Requiere.pdf', '2026-06-03 08:05', self::JUZGADO.' Rad. '.self::R00),
        ];

        $r = $this->correr($caso);

        $this->assertSame(1, $r->nuevosDocumentos);
        $doc = Documento::firstOrFail();
        $this->assertSame('https://cpnu.test/Descarga/Documento/9001', $doc->url_descarga);
        $act = Actuacion::firstOrFail();
        $this->assertSame($act->id, $doc->actuacion_id);
        $this->assertSame('2026-06-04', $act->fecha_fijacion->format('Y-m-d'));
        $this->assertSame('portal_estado', $act->fecha_fijacion_origen);
        $this->assertSame('050', $act->numero_estado);
        $pivot = DB::table('actuacion_publicacion')->get();
        $this->assertCount(1, $pivot);
        $this->assertSame(Publicacion::where('portal_file_entry_id', 302)->value('id'), (int) $pivot[0]->publicacion_id);
        $this->assertSame('alta', $pivot[0]->confianza);
        $this->assertSame('2026-06-04', Publicacion::where('portal_file_entry_id', 302)->first()->fecha_fijacion->format('Y-m-d'));
    }

    public function test_falla_de_documentos_es_secundaria_y_se_reintenta_cada_6_horas(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true)];
        $this->cpnu->documentos[11] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 500');

        $r = $this->correr($caso);

        $this->assertSame(1, Actuacion::count());
        $this->assertNotEmpty($r->secundarios['cpnu']);
        $this->assertSame('ok', $this->ultimaRevision('cpnu')->resultado);
        $this->assertSame('secundario', $this->ultimaRevision('cpnu')->error_tipo);
        $this->assertSame(1, Actuacion::first()->documentos_intentos);

        $this->correr($caso);
        $this->assertCount(1, $this->cpnu->llamadasDe('documentos'));

        $this->cpnu->documentos[11] = [new DocumentoCpnu(9001, 'AutoRequiere.pdf', null, 'PDF', null)];
        $this->travel(7)->hours();
        $r = $this->correr($caso);
        $this->assertCount(2, $this->cpnu->llamadasDe('documentos'));
        $this->assertSame(1, $r->nuevosDocumentos);
        $this->assertSame(1, Documento::count());

        $this->travel(7)->hours();
        $this->correr($caso);
        $this->assertCount(2, $this->cpnu->llamadasDe('documentos'));
    }

    public function test_documentos_vacios_se_dejan_de_pedir_tras_3_intentos(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true)];

        for ($i = 0; $i < 5; $i++) {
            $this->correr($caso);
            $this->travel(7)->hours();
        }

        $this->assertCount(3, $this->cpnu->llamadasDe('documentos'));
        $this->assertSame(3, Actuacion::first()->documentos_intentos);
    }

    // ------------------------------------------------------------------ portal

    public function test_pdf_con_forma_corta_de_otra_terminacion_y_su_despacho_se_asigna_a_esa_instancia(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(201, 'AutoResuelveRecurso.pdf', '2026-05-18 09:17', 'Tribunal Superior de Medellín - Sala Civil. Rad. 2024-00001-03 resuelve'),
        ];

        $this->correr($caso);

        $p = Publicacion::where('portal_file_entry_id', 201)->firstOrFail();
        $piv = $this->pivote(201, $caso);
        $this->assertSame(Instancia::where('radicado', self::R03)->value('id'), $piv->instancia_id);
        $this->assertSame('automatica', $piv->asignacion);
        $this->assertSame('providencia', $p->tipo);
        $this->assertSame('https://portal.test/documents/1/2/201.pdf', $p->url_pdf);
        Event::assertDispatchedTimes(PublicacionNueva::class, 1);
        Event::assertDispatched(PublicacionNueva::class, fn ($e) => $e->publicacionId === $p->id && $e->casoId === $caso->id);
    }

    public function test_forma_corta_con_otro_despacho_queda_por_revisar(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(209, 'Auto.pdf', '2026-05-18 09:17', self::JUZGADO.' Rad. 2024-00001-03'),
        ];

        $this->correr($caso);

        $piv = $this->pivote(209, $caso);
        $this->assertNull($piv->instancia_id);
        $this->assertSame('por_revisar', $piv->asignacion);
    }

    public function test_forma_corta_sin_despacho_queda_por_revisar(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(210, 'Auto.pdf', '2026-05-18 09:17', 'Rad. 2024-00001-03')];

        $this->correr($caso);

        $this->assertSame('por_revisar', $this->pivote(210, $caso)->asignacion);
    }

    public function test_radicado_completo_con_su_despacho_asigna_la_instancia(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R03] = [
            PortalFalso::resultado(202, '05001-31-03-001-2024-00001-00 Auto.pdf', '2026-05-18 09:17', 'Juzgado 1 Civil del Circuito de Medellín'),
        ];

        $this->correr($caso);

        $this->assertSame(Instancia::where('radicado', self::R00)->value('id'), $this->pivote(202, $caso)->instancia_id);
    }

    public function test_radicado_completo_de_la_instancia_de_otro_despacho_queda_por_revisar(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(211, 'Auto.pdf', '2026-05-18 09:17', self::TRIBUNAL.' radicado '.self::R00),
        ];

        $this->correr($caso);

        $this->assertNull($this->pivote(211, $caso)->instancia_id);
    }

    /**
     * Antes de la regla del radicado exacto (Task 10) quedaba por_revisar. Ahora la trajo la
     * búsqueda por el radicado completo, el caso tiene una sola instancia seguida y el texto nombra
     * su juzgado: va a ella. Con dos instancias sigue por revisar (test siguiente).
     */
    public function test_pdf_sin_radicado_identificable_va_a_la_unica_instancia_por_el_radicado_exacto(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(203, 'AutoOrdenaOficiar.pdf', '2026-05-18 09:17', self::JUZGADO.' Se ordena oficiar 2024-00001'),
        ];

        $this->correr($caso);

        $piv = $this->pivote(203, $caso);
        $this->assertSame((int) $caso->instancias()->sole()->id, (int) $piv->instancia_id);
        $this->assertSame('automatica', $piv->asignacion);
    }

    public function test_pdf_que_menciona_dos_terminaciones_sin_despacho_queda_por_revisar(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(204, 'Auto.pdf', '2026-05-18 09:17', '2024-00001-00 y 2024-00001-03'),
        ];

        $this->correr($caso);

        $this->assertNull($this->pivote(204, $caso)->instancia_id);
    }

    public function test_url_pdf_fallida_se_reintenta_cada_6_horas_hasta_5_veces(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(212, 'Auto.pdf', '2026-05-18 09:17')];
        $this->portal->pdfFalla[212] = true;

        $r = $this->correr($caso);
        $this->assertNotEmpty($r->secundarios['portal']);
        $this->assertSame('ok', $this->ultimaRevision('portal')->resultado);
        $this->assertSame('secundario', $this->ultimaRevision('portal')->error_tipo);
        $this->assertSame(1, Publicacion::first()->url_pdf_intentos);

        $this->correr($caso);
        $this->assertCount(1, $this->portal->llamadasDe('pdf'));

        for ($i = 0; $i < 6; $i++) {
            $this->travel(7)->hours();
            $this->correr($caso);
        }
        $this->assertCount(5, $this->portal->llamadasDe('pdf'));
        $this->assertSame(5, Publicacion::first()->url_pdf_intentos);
        $this->assertNull(Publicacion::first()->url_pdf);
    }

    public function test_url_pdf_reintentada_con_exito_se_guarda(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(213, 'Auto.pdf', '2026-05-18 09:17')];
        $this->portal->pdfFalla[213] = true;
        $this->correr($caso);

        unset($this->portal->pdfFalla[213]);
        $this->travel(7)->hours();
        $this->correr($caso);

        $this->assertSame('https://portal.test/documents/1/2/213.pdf', Publicacion::first()->url_pdf);
        $this->assertSame(2, Publicacion::first()->url_pdf_intentos);
    }

    /** @return array<string, array{0: bool}> */
    public static function ordenes(): array
    {
        return ['A primero' => [true], 'B primero' => [false]];
    }

    #[DataProvider('ordenes')]
    public function test_estado_que_lista_dos_casos_seguidos_queda_en_ambos(bool $aPrimero): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $radA = self::R00;
        $radB = '05001310300120240000200';
        $this->seguir($org, $admin, $radA);
        $this->seguir($org, $admin, $radB);
        $casoA = Caso::where('radicado_base', substr($radA, 0, 21))->firstOrFail();
        $casoB = Caso::where('radicado_base', substr($radB, 0, 21))->firstOrFail();
        $this->procesoSimple(1, $radA, '050013103001');
        $this->procesoSimple(2, $radB, '050013103001');
        $estado = PortalFalso::resultado(401, 'ESTADO 047 juzgado 001_19-05-2026.pdf', '2026-05-18 09:17', self::JUZGADO." {$radA} {$radB}");
        $this->portal->resultados[$radA] = [$estado];
        $this->portal->resultados[$radB] = [$estado];

        foreach ($aPrimero ? [$casoA, $casoB] : [$casoB, $casoA] as $caso) {
            $this->correr($caso);
        }

        $this->assertSame(1, Publicacion::count());
        $this->assertSame(Instancia::where('radicado', $radA)->value('id'), $this->pivote(401, $casoA)->instancia_id);
        $this->assertSame(Instancia::where('radicado', $radB)->value('id'), $this->pivote(401, $casoB)->instancia_id);
        $pubId = Publicacion::first()->id;
        Event::assertDispatchedTimes(PublicacionNueva::class, 2);
        Event::assertDispatched(PublicacionNueva::class, fn ($e) => $e->publicacionId === $pubId && $e->casoId === $casoA->id);
        Event::assertDispatched(PublicacionNueva::class, fn ($e) => $e->publicacionId === $pubId && $e->casoId === $casoB->id);
        $this->assertCount(1, $this->portal->llamadasDe('pdf'));
        $this->assertSame('047', Instancia::where('radicado', $radB)->first()->publicaciones->first()->numero_estado);
    }

    public function test_publicacion_por_revisar_se_asigna_cuando_aparece_la_instancia(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(214, 'Auto.pdf', '2026-05-18 09:17', self::JUZGADO.' '.self::R00)];
        $this->correr($caso);
        $this->assertNull($this->pivote(214, $caso)->instancia_id);

        $this->procesoSimple();
        $this->correr($caso);

        $piv = $this->pivote(214, $caso);
        $this->assertSame(Instancia::first()->id, $piv->instancia_id);
        $this->assertSame('automatica', $piv->asignacion);
    }

    // ------------------------------------------------------------------ fijación

    public function test_fecha_de_fijacion_del_ejemplo_del_spec_y_vinculo_por_portal(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(1, 'Auto Ordena', '2026-05-14', '2026-05-16', null, null, true),
            CpnuFalso::nuevaActuacion(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
            CpnuFalso::nuevaActuacion(5, 'Auto Fija Fecha', '2026-05-06', '2026-05-10', '2026-05-11', '2026-05-11', true),
            CpnuFalso::nuevaActuacion(6, 'Fijacion Estado', '2026-05-11', '2026-05-10', '2026-05-11', '2026-05-11'),
            CpnuFalso::nuevaActuacion(7, 'Fijación En Lista (5) Dias', '2024-12-18', '2024-12-17', '2024-12-18', '2025-01-15'),
            CpnuFalso::nuevaActuacion(8, 'Agregar Memorial', '2026-03-02', '2026-03-02'),
        ];
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(101, 'ESTADO 047 juzgado de prueba 001 ciudad_19-05-2026.pdf', '2026-05-18 09:17', self::JUZGADO.' '.self::R00),
            PortalFalso::resultado(104, 'ESTADO 045 juzgado de prueba 001 ciudad_11-05-2026.pdf', '2026-05-10 12:45', self::JUZGADO.' '.self::R00),
            PortalFalso::resultado(105, 'AutoFijaFecha.pdf', '2026-05-10 12:45', self::JUZGADO.' Rad '.self::R00),
        ];

        $this->correr($caso);

        $a = fn (int $id) => Actuacion::where('cpnu_id_reg_actuacion', $id)->firstOrFail();
        $this->assertSame('2026-05-19', $a(1)->fecha_fijacion->format('Y-m-d'));
        $this->assertSame('cpnu_fijacion', $a(1)->fecha_fijacion_origen);
        $this->assertSame('047', $a(1)->numero_estado);
        $this->assertSame('2026-05-11', $a(5)->fecha_fijacion->format('Y-m-d'));
        $this->assertNull($a(5)->termino_inicio);
        $this->assertSame('2025-01-15', $a(7)->termino_fin->format('Y-m-d'));
        $this->assertNull($a(8)->fecha_fijacion);
        $this->assertSame('por_confirmar', $a(8)->fecha_fijacion_origen);
        $this->assertTrue($a(3)->es_fijacion_estado);
        $this->assertFalse($a(1)->fecha_fijacion_ambigua);
        $this->assertSame('alta', DB::table('actuacion_publicacion')
            ->where('actuacion_id', $a(5)->id)
            ->where('publicacion_id', Publicacion::where('portal_file_entry_id', 105)->value('id'))
            ->value('confianza'));
        Event::assertNotDispatched(ActuacionActualizada::class);
    }

    public function test_por_confirmar_que_obtiene_fecha_emite_actuacion_actualizada(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(1, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        $this->correr($caso);
        $this->assertSame('por_confirmar', Actuacion::first()->fecha_fijacion_origen);
        Event::fake([ActuacionNueva::class, ActuacionActualizada::class]);

        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, '2026-05-19')];
        $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19');
        $this->correr($caso);

        $auto = Actuacion::where('cpnu_id_reg_actuacion', 1)->first();
        $this->assertSame('2026-05-19', $auto->fecha_fijacion->format('Y-m-d'));
        $this->assertNotNull($auto->actualizada_at);
        Event::assertDispatchedTimes(ActuacionActualizada::class, 1);
        Event::assertDispatched(ActuacionActualizada::class, fn ($e) => $e->actuacionId === $auto->id
            && $e->fechaAnterior === null && $e->fechaNueva === '2026-05-19');
        Event::assertDispatchedTimes(ActuacionNueva::class, 1);

        Event::fake([ActuacionNueva::class, ActuacionActualizada::class]);
        $this->viejaRevision();
        $this->correr($caso);
        Event::assertNothingDispatched();
    }

    public function test_fijacion_solo_se_recalcula_con_novedades_o_cada_24_horas(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(1, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            CpnuFalso::nuevaActuacion(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ];
        $this->correr($caso);
        $primera = $caso->fresh()->fijacion_recalculada_at;
        Actuacion::where('cpnu_id_reg_actuacion', 1)->update(['fecha_fijacion' => null]);

        $this->travel(1)->hours();
        $this->correr($caso);
        $this->assertNull(Actuacion::where('cpnu_id_reg_actuacion', 1)->first()->fecha_fijacion);
        $this->assertEquals($primera, $caso->fresh()->fijacion_recalculada_at);

        $this->travel(24)->hours();
        $this->correr($caso);
        $this->assertSame('2026-05-19', Actuacion::where('cpnu_id_reg_actuacion', 1)->first()->fecha_fijacion?->format('Y-m-d'));
    }

    public function test_lote_es_por_minuto_y_autor_cada_providencia_toma_solo_la_fecha_de_su_juzgado(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(701, 'ESTADO 047 juzgado A_19-05-2026.pdf', '2026-05-18 09:17', self::R00, 'Juan Pérez'),
            PortalFalso::resultado(702, 'AutoA.pdf', '2026-05-18 09:17', self::R00, ' JUAN  PEREZ '),
            PortalFalso::resultado(703, 'ESTADO 012 juzgado B_20-05-2026.pdf', '2026-05-18 09:17', self::R00, 'María Gómez'),
            PortalFalso::resultado(704, 'AutoB.pdf', '2026-05-18 09:17', self::R00, 'María Gómez'),
        ];

        $this->correr($caso);

        $fecha = fn (int $id) => Publicacion::where('portal_file_entry_id', $id)->first()->fecha_fijacion?->format('Y-m-d');
        $this->assertSame('2026-05-19', $fecha(702));
        $this->assertSame('2026-05-20', $fecha(704));
    }

    public function test_providencia_sin_su_estado_no_toma_la_fecha_de_otro_juzgado_del_mismo_minuto(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(711, 'AutoA.pdf', '2026-05-18 09:17', self::R00, 'Juan Pérez'),
            PortalFalso::resultado(712, 'ESTADO 012 juzgado B_20-05-2026.pdf', '2026-05-18 09:17', self::R00, 'María Gómez'),
            PortalFalso::resultado(713, 'AutoSinAutor.pdf', '2026-05-18 09:17', self::R00, ''),
        ];

        $this->correr($caso);

        $this->assertNull(Publicacion::where('portal_file_entry_id', 711)->first()->fecha_fijacion);
        $this->assertNull(Publicacion::where('portal_file_entry_id', 713)->first()->fecha_fijacion);
    }

    public function test_paso_portal_de_una_actuacion_usa_el_lote_de_su_autor(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true)];
        $this->cpnu->documentos[11] = [new DocumentoCpnu(9001, 'AutoRequiere.pdf', null, 'PDF', null)];
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(721, 'ESTADO 050 juzgado 001_04-06-2026.pdf', '2026-06-03 08:05', self::JUZGADO.' '.self::R00, 'Otro Funcionario'),
            PortalFalso::resultado(722, 'AutoRequiere.pdf', '2026-06-03 08:05', self::JUZGADO.' '.self::R00, 'Funcionario'),
        ];

        $this->correr($caso);

        $act = Actuacion::firstOrFail();
        $this->assertNull($act->fecha_fijacion);
        $this->assertSame('por_confirmar', $act->fecha_fijacion_origen);
    }

    public function test_despacho_con_ordinal_y_oralidad_asigna_la_instancia(): void
    {
        $caso = $this->dosInstancias();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(731, 'Auto.pdf', '2026-05-18 09:17', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE ORALIDAD DE MEDELLÍN Rad. 2024-00001-00'),
        ];

        $this->correr($caso);

        $this->assertSame(Instancia::where('radicado', self::R00)->value('id'), $this->pivote(731, $caso)->instancia_id);
    }

    public function test_error_en_la_fijacion_queda_en_una_revision_de_fijacion(): void
    {
        Exceptions::fake();
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(1, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            CpnuFalso::nuevaActuacion(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ];
        Actuacion::updating(fn () => throw new RuntimeException('fallo al guardar la fijación'));

        $r = $this->correr($caso);

        $this->assertSame('interno', $r->errores['fijacion'][0]['tipo']);
        $rev = $this->ultimaRevision('fijacion');
        $this->assertSame('error', $rev->resultado);
        $this->assertSame('interno', $rev->error_tipo);
        $this->assertStringContainsString('fallo al guardar', $rev->error_mensaje);
        $this->assertNull($caso->fresh()->fijacion_recalculada_at);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'fallo al guardar la fijación');
    }
}
