<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\DocumentoCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\SujetoCpnu;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class ReconciliadorCasoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private const R03 = '05001310300120240000103';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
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

        return Caso::firstOrFail();
    }

    private function correr(Caso $caso, array $fuentes = ['cpnu', 'portal']): ResultadoRecoleccion
    {
        return app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, $fuentes);
    }

    /** Un proceso en el juzgado 001 para R00. */
    private function procesoSimple(int $id = 1, string $radicado = self::R00, string $cod = '050013103001', ?string $fechaUltima = '2026-05-16'): void
    {
        $this->cpnu->procesos[$radicado][] = CpnuFalso::nuevoProceso($id, $radicado, $fechaUltima);
        $this->cpnu->detalles[$id] = CpnuFalso::nuevoDetalle($id, $radicado, $cod);
    }

    private function viejaRevision(): void
    {
        Instancia::query()->update(['ultima_revision_at' => now()->subHours(25), 'detalle_revisado_at' => now()->subHours(25)]);
    }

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
        $this->assertNotNull(Actuacion::first()->vista_primera_vez_at);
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
            PortalFalso::resultado(101, 'ESTADO 047 juzgado 001_19-05-2026.pdf', '2026-05-18 09:17', 'Proceso '.self::R00),
        ];
        $this->correr($caso);
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);

        $r = $this->correr($caso);

        Event::assertNothingDispatched();
        $this->assertSame(0, $r->nuevasActuaciones + $r->nuevasPublicaciones + $r->nuevasInstancias + $r->nuevosDocumentos);
        $this->assertSame(1, Instancia::count());
        $this->assertSame(2, Actuacion::count());
        $this->assertSame(1, Publicacion::count());
        // Sin cambio de fechaUltimaActuacion y revisión reciente: no se piden actuaciones ni detalle otra vez.
        $this->assertCount(1, $this->cpnu->llamadasDe('actuaciones'));
        $this->assertCount(1, $this->cpnu->llamadasDe('detalle'));
        $this->assertSame('sin_cambios', Revision::where('fuente', 'cpnu')->latest('id')->value('resultado'));
        $this->assertSame('sin_cambios', Revision::where('fuente', 'portal')->latest('id')->value('resultado'));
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
        $this->assertStringContainsString('conocida', (string) Revision::where('fuente', 'cpnu')->latest('id')->value('error_mensaje'));
    }

    public function test_pdf_con_forma_corta_de_otra_terminacion_se_asigna_a_esa_instancia(): void
    {
        $caso = $this->caso(self::R00, self::R03);
        $this->procesoSimple(1, self::R00, '050013103001');
        $this->procesoSimple(2, self::R03, '050012203000');
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(201, 'AutoResuelveRecurso.pdf', '2026-05-18 09:17', 'TRIBUNAL SUPERIOR Rad. 2024-00001-03 resuelve'),
        ];

        $this->correr($caso);

        $p = Publicacion::where('portal_file_entry_id', 201)->firstOrFail();
        $this->assertSame(Instancia::where('radicado', self::R03)->value('id'), $p->instancia_id);
        $this->assertSame('automatica', $p->asignacion);
        $this->assertSame('providencia', $p->tipo);
        $this->assertSame('https://portal.test/documents/1/2/201.pdf', $p->url_pdf);
        $this->assertSame($caso->id, $p->caso_id);
        Event::assertDispatchedTimes(PublicacionNueva::class, 1);
    }

    public function test_radicado_completo_en_el_titulo_asigna_la_instancia(): void
    {
        $caso = $this->caso(self::R00, self::R03);
        $this->procesoSimple(1, self::R00, '050013103001');
        $this->procesoSimple(2, self::R03, '050012203000');
        $this->portal->resultados[self::R03] = [
            PortalFalso::resultado(202, '05001-31-03-001-2024-00001-00 Auto.pdf', '2026-05-18 09:17'),
        ];

        $this->correr($caso);

        $this->assertSame(Instancia::where('radicado', self::R00)->value('id'), Publicacion::first()->instancia_id);
    }

    public function test_pdf_sin_radicado_identificable_queda_por_revisar(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(203, 'AutoOrdenaOficiar.pdf', '2026-05-18 09:17', 'Se ordena oficiar 2024-00001'),
        ];

        $this->correr($caso);

        $p = Publicacion::firstOrFail();
        $this->assertNull($p->instancia_id);
        $this->assertSame('por_revisar', $p->asignacion);
    }

    public function test_pdf_que_menciona_dos_terminaciones_queda_por_revisar(): void
    {
        $caso = $this->caso(self::R00, self::R03);
        $this->procesoSimple(1, self::R00, '050013103001');
        $this->procesoSimple(2, self::R03, '050012203000');
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(204, 'Auto.pdf', '2026-05-18 09:17', '2024-00001-00 y 2024-00001-03'),
        ];

        $this->correr($caso);

        $this->assertNull(Publicacion::first()->instancia_id);
    }

    public function test_cpnu_vacio_es_solo_portal(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(205, 'Auto '.self::R00.'.pdf', '2026-05-18 09:17'),
        ];

        $r = $this->correr($caso);

        $this->assertSame([self::R00], $r->soloPortal);
        $this->assertSame(0, Instancia::count());
        $p = Publicacion::firstOrFail();
        $this->assertNull($p->instancia_id);
        $this->assertSame('por_revisar', $p->asignacion);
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

    public function test_solo_las_fuentes_pedidas(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();

        $this->correr($caso, ['portal']);

        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(0, Revision::where('fuente', 'cpnu')->count());
        $this->assertSame(1, Revision::where('fuente', 'portal')->count());
    }

    public function test_detalle_sin_cod_despacho_no_crea_instancia_y_registra_error_formato(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00, null);

        $r = $this->correr($caso);

        $this->assertSame(0, Instancia::count());
        $this->assertSame('formato', $r->errores['cpnu'][0]['tipo']);
        $this->assertSame('formato', Revision::where('fuente', 'cpnu')->value('error_tipo'));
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

    public function test_documentos_de_cpnu_se_guardan_y_vinculan_con_la_providencia_del_portal(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true)];
        $this->cpnu->documentos[11] = [new DocumentoCpnu(9001, 'Auto_Requiere.PDF', 'Auto', 'PDF', '2026-06-02')];
        $this->portal->resultados[self::R00] = [
            PortalFalso::resultado(301, 'ESTADO 050 juzgado 001_04-06-2026.pdf', '2026-06-03 08:05', 'Estado '.self::R00),
            PortalFalso::resultado(302, 'Auto  Requiere.pdf', '2026-06-03 08:05', 'Rad. '.self::R00),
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
        // La providencia hereda la fecha del estado de su lote.
        $this->assertSame('2026-06-04', Publicacion::where('portal_file_entry_id', 302)->first()->fecha_fijacion->format('Y-m-d'));
    }

    public function test_falla_de_documentos_no_aborta_el_caso(): void
    {
        $caso = $this->caso();
        $this->procesoSimple();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true)];
        $this->cpnu->documentos[11] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 500');

        $r = $this->correr($caso);

        $this->assertSame(1, Actuacion::count());
        $this->assertNotEmpty($r->errores['cpnu']);
    }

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
            PortalFalso::resultado(101, 'ESTADO 047 juzgado de prueba 001 ciudad_19-05-2026.pdf', '2026-05-18 09:17', self::R00),
            PortalFalso::resultado(104, 'ESTADO 045 juzgado de prueba 001 ciudad_11-05-2026.pdf', '2026-05-10 12:45', self::R00),
            PortalFalso::resultado(105, 'AutoFijaFecha.pdf', '2026-05-10 12:45', 'Rad '.self::R00),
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
        // Vínculo del vinculador: una actuación y una providencia en el estado del 11-may → alta.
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

        // Tercera corrida: nada nuevo.
        Event::fake([ActuacionNueva::class, ActuacionActualizada::class]);
        $this->viejaRevision();
        $this->correr($caso);
        Event::assertNothingDispatched();
    }
}
