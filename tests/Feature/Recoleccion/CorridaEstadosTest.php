<?php

namespace Tests\Feature\Recoleccion;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Jobs\DescargarEstadoDespacho;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\EstadoFila;
use App\Models\Publicacion;
use App\Recoleccion\CorridaEstados;
use App\Recoleccion\EstadosDelDia;
use App\Recoleccion\ResumenCorrida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Corrida de estados por juzgado (Plan 2c, Task 3): búsqueda exacta, vista, PDF, filas solo de
 * radicados seguidos y cola prioritaria. HTTP falso; todo sintético.
 */
class CorridaEstadosTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    /** Seguido, del juzgado de familia 009. */
    private const RAD_A = '08001311000920260012300';

    /** Seguido, del mismo juzgado. */
    private const RAD_B = '08001311000920260014500';

    /** Ajeno: no se sigue (ni su caso). */
    private const RAD_X = '08001311000920260020100';

    private const DIA = '26-11-2026';

    private const ENCABEZADO = 'Jueves, 26 De Noviembre De 2026';

    /** @var array<string, list<array{0: int, 1: string}>> consulta exacta => resultados */
    private array $busquedas = [];

    /** @var array<int, string> fileEntryId => bytes del PDF */
    private array $pdfs = [];

    private bool $busquedaFalla = false;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 13:00:00'); // 08:00 Bogotá
        $this->prepararEscenarioEstados();
        Http::fake(fn (Request $req) => $this->responder($req));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function responder(Request $req)
    {
        $url = $req->url();
        if (str_contains($url, '/web/publicaciones-procesales/search')) {
            if ($this->busquedaFalla) {
                return Http::response('caído', 503);
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            return Http::response(self::htmlBusqueda($this->busquedas[$q['q'] ?? ''] ?? []), 200);
        }
        if (str_contains($url, 'find_file_entry')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            return Http::response(self::htmlVista((int) $q['fileEntryId']), 200);
        }
        if (preg_match('#/documents/\d+/\d+/estado_(\d+)\.pdf#', $url, $m)) {
            return Http::response($this->pdfs[(int) $m[1]] ?? '', 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response('no', 404);
    }

    private function consulta(string $prefijo = self::PREF_FAM9, string $dia = self::DIA): string
    {
        return '"'.$prefijo.'_'.$dia.'"';
    }

    /** Publica en el portal falso un estado (búsqueda exacta + PDF). */
    private function publicar(int $id, array $lineas, string $prefijo = self::PREF_FAM9, string $titulo = '', string $dia = self::DIA): void
    {
        $consulta = $this->consulta($prefijo, $dia);
        $this->busquedas[$consulta][] = [$id, $titulo !== '' ? $titulo : $prefijo.'_'.$dia.' ('.count($this->busquedas[$consulta] ?? []) + 1 .').pdf'];
        $this->pdfs[$id] = self::pdf($lineas);
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $filas */
    private function estado(array $filas, string $numero = '203', ?int $registros = null, string $encabezado = self::ENCABEZADO, string $juzgado = self::JUZGADO_FAM9): array
    {
        return self::lineasEstado($juzgado, $numero, $encabezado, $filas, $registros);
    }

    private function filasTipicas(): array
    {
        return [
            [self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA'],
            [self::RAD_X, '25/11/2026', 'AUTO NIEGA'],
            [self::RAD_B, '24/11/2026', 'AUTO FIJA FECHA'],
        ];
    }

    private function correr(): ResumenCorrida
    {
        return app(CorridaEstados::class)->ejecutar(Carbon::parse('2026-11-26', 'America/Bogota'), enLinea: true);
    }

    private function enviosA(string $cola): array
    {
        $ids = [];
        Queue::assertPushedOn($cola, RecolectarLote::class, function (RecolectarLote $j) use (&$ids) {
            $ids = array_merge($ids, $j->casoIds);

            return true;
        });
        sort($ids);

        return $ids;
    }

    private function pedidosPdf(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/documents/'))->count();
    }

    // ------------------------------------------------------------------ de punta a punta

    public function test_de_punta_a_punta_guarda_solo_las_filas_seguidas_y_manda_a_prioritaria(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $b = $this->instanciaSeguida(self::RAD_B, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()));

        $r = $this->correr();

        // Búsqueda: SOLO la frase exacta entre comillas.
        Http::assertSent(function (Request $req) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

            return str_contains($req->url(), '/search') && ($q['q'] ?? null) === $this->consulta();
        });
        $this->assertSame(0, Http::recorded(function (Request $req) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

            return str_contains($req->url(), '/search') && ! str_starts_with((string) ($q['q'] ?? ''), '"');
        })->count());

        $pub = Publicacion::sole();
        $this->assertSame('estado', $pub->tipo);
        $this->assertSame('203', $pub->numero_estado);
        $this->assertSame('2026-11-26', $pub->fecha_fijacion->toDateString());
        $this->assertFalse($pub->estado_incompleto);
        $this->assertNotNull($pub->estado_leido_at);
        $this->assertSame(8101, (int) $pub->portal_file_entry_id);

        $filas = EstadoFila::orderBy('radicado')->get();
        $this->assertSame([self::RAD_A, self::RAD_B], $filas->pluck('radicado')->all());
        $this->assertSame(['2026-11-25', '2026-11-24'], $filas->map(fn ($f) => $f->fecha_auto->toDateString())->all());
        $this->assertSame(['AUTO ADMITE DEMANDA', 'AUTO FIJA FECHA'], $filas->pluck('anotacion')->all());
        $this->assertSame([$a->id, $b->id], $filas->pluck('instancia_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([EstadoFila::AUTOMATICA, EstadoFila::AUTOMATICA], $filas->pluck('asignacion')->all());
        // Nada del radicado ajeno.
        $this->assertSame(0, EstadoFila::where('radicado', self::RAD_X)->count());
        $this->assertSame(0, Caso::where('radicado_base', substr(self::RAD_X, 0, 21))->count());

        $cp = DB::table('caso_publicacion')->orderBy('caso_id')->get();
        $this->assertSame([[$a->caso_id, $a->id, 'automatica'], [$b->caso_id, $b->id, 'automatica']],
            $cp->map(fn ($c) => [(int) $c->caso_id, (int) $c->instancia_id, $c->asignacion])->all());

        $esperados = [$a->caso_id, $b->caso_id];
        sort($esperados);
        $this->assertSame($esperados, $this->enviosA('prioritaria'));
        Queue::assertPushedOn('prioritaria', RecolectarLote::class, fn (RecolectarLote $j) => $j->prioritaria && $j->fuentes === ['cpnu', 'portal']);
        Queue::assertNotPushed(RecolectarLote::class, fn (RecolectarLote $j) => ! $j->prioritaria);

        $fila = DespachoPortal::sole();
        $this->assertSame('2026-11-26', $fila->ultimo_estado_fecha->toDateString());
        $this->assertNotNull($fila->ultimo_intento_at);

        $this->assertSame(1, $r->juzgados);
        $this->assertSame(1, $r->estadosEncontrados);
        $this->assertSame(1, $r->estadosLeidos);
        $this->assertSame(0, $r->estadosIncompletos);
        $this->assertSame(2, $r->filasSeguidas);
        $this->assertSame(2, $r->casosPrioritaria);
    }

    public function test_despacha_un_trabajo_por_juzgado_con_prefijo_y_el_resto_por_radicado(): void
    {
        Queue::fake();
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $civ = $this->instanciaSeguida('08758400300420260045600', self::CIV4);          // sin prefijo
        $sf = $this->instanciaSeguida('08001311000120260000100', 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA'); // sin formato
        $sinDespacho = $this->seguir($this->org, $this->admin, '08001311000220260000200'); // sin instancia
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->despachoPortal('JUZGADO 001 DE FAMILIA DE BARRANQUILLA', 'juzgado de circuito - familia 001 barranquilla', ['sin_formato' => true]);

        $r = app(CorridaEstados::class)->ejecutar(Carbon::parse('2026-11-26', 'America/Bogota'));

        // El juzgado sin formato también se sigue intentando (y sus casos van por radicado).
        Queue::assertPushedOn('estados', DescargarEstadoDespacho::class, fn ($j) => $j->dia === '2026-11-26');
        Queue::assertPushed(DescargarEstadoDespacho::class, 2);
        $esperados = [$civ->caso_id, $sf->caso_id, $sinDespacho->caso_id];
        sort($esperados);
        $this->assertSame($esperados, $this->enviosA('recoleccion'));
        // Task 11: CPNU (ligera) en recoleccion; el portal aparte. A las 08:00 de un día hábil (ventana de
        // la garantía) los casos sin portal desde las 08:00 van a la cola portal-ventana.
        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => ! $j->prioritaria && $j->fuentes === ['cpnu'] && $j->ligera);
        $this->assertSame($esperados, $this->enviosA('portal-ventana'));
        $this->assertSame(2, $r->juzgados);
        $this->assertSame(1, $r->sinPrefijo);
        $this->assertSame(1, $r->sinFormato);
        $this->assertSame(3, $r->porRadicado);

        // Otra corrida enseguida no vuelve a encolar los mismos casos por radicado.
        app(CorridaEstados::class)->ejecutar(Carbon::parse('2026-11-26', 'America/Bogota'));
        $this->assertCount(3, $this->enviosA('recoleccion'));
    }

    public function test_prefijo_alterno_que_encuentra_el_estado_pasa_a_principal(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, 'juzgado 009 familia barranquilla', ['prefijos_alternos' => ['otro prefijo viejo', self::PREF_FAM9]]);
        $this->publicar(8101, $this->estado($this->filasTipicas()));

        $this->correr();

        $fila = DespachoPortal::sole();
        $this->assertSame(self::PREF_FAM9, $fila->prefijo_portal);
        $this->assertSame(['juzgado 009 familia barranquilla', 'otro prefijo viejo'], $fila->prefijos_alternos);
        $this->assertSame(1, EstadoFila::count());
        // Los prefijos se probaron en orden.
        $consultas = Http::recorded(fn (Request $r) => str_contains($r->url(), '/search'))->map(function ($p) {
            parse_str((string) parse_url($p[0]->url(), PHP_URL_QUERY), $q);

            return $q['q'];
        })->values()->all();
        $dias = [self::DIA, '25-11-2026', '24-11-2026']; // el día y los 2 hábiles anteriores
        $esperadas = [];
        foreach (['juzgado 009 familia barranquilla', 'otro prefijo viejo', self::PREF_FAM9] as $p) {
            foreach ($dias as $d) {
                $esperadas[] = $this->consulta($p, $d);
            }
        }
        $this->assertSame($esperadas, $consultas);
    }

    public function test_pdf_que_no_es_de_justicia_xxi_deja_el_juzgado_sin_formato_y_sus_casos_por_radicado(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, ['Acta de reparto', 'Texto libre sin formato de Justicia XXI']);

        $r = $this->correr();

        $fila = DespachoPortal::sole();
        $this->assertTrue($fila->sin_formato);
        $this->assertNotNull($fila->sin_formato_desde);
        $this->assertNotNull($fila->sin_formato_confirmado_at);
        $this->assertSame([$a->caso_id], $this->enviosA('recoleccion'));
        $this->assertSame(0, EstadoFila::count());
        $this->assertNull(Publicacion::first()?->estado_leido_at);
        $this->assertSame(1, $r->sinFormato);
        $this->assertSame(1, $r->porRadicado);
    }

    public function test_un_pdf_ilegible_no_se_vuelve_a_descargar_y_solo_se_prueban_estados_nuevos(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, ['Acta de reparto', 'Texto libre sin formato de Justicia XXI']);
        $this->correr();

        $this->assertNotNull(Publicacion::where('portal_file_entry_id', 8101)->sole()->lectura_fallida_at);

        Carbon::setTestNow('2026-11-26 17:00:00');
        $this->correr();
        $this->assertSame(1, $this->pedidosPdf()); // el ilegible no se vuelve a pedir

        // Un estado NUEVO del juzgado sin formato sí se prueba (y, legible, limpia el flag).
        $this->publicar(8102, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']], '204'));
        Carbon::setTestNow('2026-11-26 19:00:00');
        $this->correr();
        $this->assertSame(2, $this->pedidosPdf());
        $this->assertFalse(DespachoPortal::sole()->sin_formato);
        $this->assertSame(1, EstadoFila::count());
    }

    public function test_bomba_de_pdf_se_trata_igual_que_sin_formato(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, []);
        $flujo = gzcompress(str_repeat("\0", 3 * 1024 * 1024), 9);
        $this->pdfs[8101] = "%PDF-1.4\n1 0 obj\n<< /Length ".strlen($flujo)." /Filter /FlateDecode >>\nstream\n{$flujo}\nendstream\nendobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

        $this->correr();

        $this->assertTrue(DespachoPortal::sole()->sin_formato);
        $this->assertSame([$a->caso_id], $this->enviosA('recoleccion'));
        $this->assertSame(0, EstadoFila::count());
    }

    public function test_estado_incompleto_deja_por_revisar_guarda_la_fila_y_manda_a_prioritaria(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']], registros: 4));

        $r = $this->correr();

        $this->assertTrue(Publicacion::sole()->estado_incompleto);
        $fila = EstadoFila::sole();
        $this->assertSame(EstadoFila::POR_REVISAR, $fila->asignacion);
        $this->assertSame($a->id, (int) $fila->instancia_id);
        $cp = DB::table('caso_publicacion')->sole();
        $this->assertSame('por_revisar', $cp->asignacion);
        $this->assertNull($cp->instancia_id);
        $this->assertSame([$a->caso_id], $this->enviosA('prioritaria'));
        $this->assertSame(1, $r->estadosIncompletos);
    }

    public function test_varias_instancias_con_el_radicado_elige_la_de_este_juzgado(): void
    {
        Queue::fake([RecolectarLote::class]);
        $fam9 = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->instanciaDe($fam9->caso_id, self::RAD_A, 'JUZGADO 001 CIVIL DEL CIRCUITO DE BARRANQUILLA', [], 'Z');
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]));

        $this->correr();

        $fila = EstadoFila::sole();
        $this->assertSame($fam9->id, (int) $fila->instancia_id);
        $this->assertSame(EstadoFila::AUTOMATICA, $fila->asignacion);
        $this->assertSame($fam9->id, (int) DB::table('caso_publicacion')->value('instancia_id'));
    }

    public function test_caso_sin_instancia_con_juzgado_confirmado_se_busca_en_el_estado_de_ese_juzgado(): void
    {
        Queue::fake([RecolectarLote::class]);
        // Radicado de otro juzgado de radicación (004); la persona confirmó que sigue en el 009.
        $radicado = '08001311000420250033100';
        $seg = app(SeguirCaso::class)->ejecutar($this->org, $this->admin, Radicado::desdeTexto($radicado), [], null, '080013110009');
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['codigo' => '080013110009']);
        $this->publicar(8101, $this->estado([[$radicado, '25/11/2026', 'AUTO AVOCA CONOCIMIENTO']]));

        $r = $this->correr();

        $this->assertSame(1, $r->juzgados); // sin instancia todavía: el juzgado se busca por el confirmado
        $fila = EstadoFila::sole();
        $this->assertSame([$seg->caso_id, null, EstadoFila::POR_REVISAR], [(int) $fila->caso_id, $fila->instancia_id, $fila->asignacion]);
        $this->assertSame('por_revisar', DB::table('caso_publicacion')->sole()->asignacion);
        $this->assertContains($seg->caso_id, $this->enviosA('prioritaria'));
    }

    public function test_sin_juzgado_confirmado_el_caso_sin_instancia_no_busca_estados(): void
    {
        Queue::fake([RecolectarLote::class]);
        $radicado = '08001311000420250033100';
        $this->seguir($this->org, $this->admin, $radicado);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['codigo' => '080013110009']);
        $this->publicar(8101, $this->estado([[$radicado, '25/11/2026', 'AUTO AVOCA CONOCIMIENTO']]));

        $this->assertSame(0, $this->correr()->juzgados);
        $this->assertSame(0, EstadoFila::count());
    }

    public function test_dos_instancias_sin_juzgado_comprobado_desempata_el_juzgado_confirmado(): void
    {
        Queue::fake([RecolectarLote::class]);
        $seg = app(SeguirCaso::class)->ejecutar($this->org, $this->admin, Radicado::desdeTexto(self::RAD_A), [], null, '080013110009');
        // Privadas (sin Detalle de CPNU): códigos provisionales y sin nombre de despacho.
        $buena = $this->instanciaDe($seg->caso_id, self::RAD_A, null, ['cod_despacho_provisional' => true, 'es_privado' => true]);
        $this->instanciaDe($seg->caso_id, self::RAD_A, null, ['cod_despacho_provisional' => true, 'es_privado' => true], 'P9911');
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['codigo' => '080013110009']);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]));

        $this->correr();

        $fila = EstadoFila::sole();
        $this->assertSame([$buena->id, EstadoFila::AUTOMATICA], [(int) $fila->instancia_id, $fila->asignacion]);
        $this->assertSame([$buena->id, 'automatica'], [(int) DB::table('caso_publicacion')->value('instancia_id'), DB::table('caso_publicacion')->value('asignacion')]);
    }

    public function test_instancia_desconocida_de_un_caso_seguido_se_vincula_al_caso_y_va_a_prioritaria(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $otraInstancia = substr(self::RAD_A, 0, 21).'01'; // mismo caso, otra terminación
        $this->publicar(8101, $this->estado([[$otraInstancia, '25/11/2026', 'AUTO CONCEDE APELACION']]));

        $this->correr();

        $fila = EstadoFila::sole();
        $this->assertSame($otraInstancia, $fila->radicado);
        $this->assertSame($a->caso_id, (int) $fila->caso_id);
        $this->assertNull($fila->instancia_id);
        $this->assertSame(EstadoFila::POR_REVISAR, $fila->asignacion);
        $cp = DB::table('caso_publicacion')->sole();
        $this->assertNull($cp->instancia_id);
        $this->assertSame('por_revisar', $cp->asignacion);
        $this->assertSame([$a->caso_id], $this->enviosA('prioritaria'));
    }

    public function test_un_estado_ya_procesado_no_se_vuelve_a_descargar_ni_a_encolar(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()));

        $this->correr();
        $r = $this->correr();

        $this->assertSame(1, $this->pedidosPdf());
        $this->assertSame(1, EstadoFila::count());
        Queue::assertPushed(RecolectarLote::class, 1);
        $this->assertSame(1, $r->estadosEncontrados);
        $this->assertSame(0, $r->estadosLeidos);
    }

    public function test_una_publicacion_creada_por_radicado_sin_leer_se_lee(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()));
        Publicacion::create(['portal_file_entry_id' => 8101, 'titulo' => self::PREF_FAM9.'_'.self::DIA.' (1).pdf', 'tipo' => 'otro']);

        $this->correr();

        $this->assertSame(1, $this->pedidosPdf());
        $this->assertSame('estado', Publicacion::sole()->tipo);
        $this->assertSame(1, EstadoFila::count());
    }

    public function test_un_segundo_estado_el_mismo_dia_se_lee_en_la_corrida_siguiente(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $b = $this->instanciaSeguida(self::RAD_B, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]));
        $this->correr();

        $this->publicar(8102, $this->estado([[self::RAD_B, '25/11/2026', 'AUTO DECRETA PRUEBAS']], '204'));
        Carbon::setTestNow('2026-11-26 17:00:00');
        $this->correr();

        $this->assertSame(2, $this->pedidosPdf());
        $this->assertSame([self::RAD_A, self::RAD_B], EstadoFila::orderBy('radicado')->pluck('radicado')->all());
        $this->assertSame(['203', '204'], Publicacion::orderBy('id')->pluck('numero_estado')->all());
        $esperados = [$a->caso_id, $b->caso_id];
        sort($esperados);
        $this->assertSame($esperados, $this->enviosA('prioritaria'));
    }

    public function test_resultado_de_otro_dia_o_de_otro_juzgado_no_se_descarga(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()), titulo: self::PREF_FAM9.'_25-11-2026 (1).pdf');
        $this->publicar(8102, $this->estado($this->filasTipicas()), titulo: 'otro '.self::PREF_FAM9.'_'.self::DIA.' (1).pdf');

        $this->correr();

        $this->assertSame(0, $this->pedidosPdf());
    }

    public function test_el_mismo_caso_en_dos_estados_del_dia_va_dos_veces_a_prioritaria(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]));
        $this->publicar(8102, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO DECRETA MEDIDA']], '204'));

        $this->correr();

        $this->assertSame([$a->caso_id, $a->caso_id], $this->enviosA('prioritaria'));
        Queue::assertPushed(RecolectarLote::class, 2);
    }

    public function test_cada_fila_guarda_la_fecha_de_su_estado(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->instanciaSeguida(self::RAD_B, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        // Un PDF con dos estados: el del día y uno suplementario del día anterior.
        $this->publicar(8101, array_merge(
            $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]),
            $this->estado([[self::RAD_B, '24/11/2026', 'AUTO FIJA FECHA']], '202', encabezado: 'Miércoles, 25 De Noviembre De 2026'),
        ));

        $this->correr();

        $this->assertSame(['2026-11-26', '2026-11-25'], EstadoFila::orderBy('radicado')->get()
            ->map(fn ($f) => $f->fecha_estado->toDateString())->all());
        $this->assertSame('2026-11-26', Publicacion::sole()->fecha_fijacion->toDateString());
    }

    public function test_estado_de_un_dia_habil_anterior_subido_tarde_se_lee(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado([[self::RAD_A, '24/11/2026', 'AUTO ADMITE DEMANDA']],
            encabezado: 'Miércoles, 25 De Noviembre De 2026'), dia: '25-11-2026');

        $this->correr();

        $this->assertSame('2026-11-25', Publicacion::sole()->fecha_fijacion->toDateString());
        $this->assertSame(1, EstadoFila::count());
        $this->assertSame([$a->caso_id], $this->enviosA('prioritaria'));
        $this->assertSame('2026-11-25', DespachoPortal::sole()->ultimo_estado_fecha->toDateString());
    }

    public function test_titulo_con_la_fecha_de_generacion_del_dia_anterior_se_encuentra(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        // El estado se fija el 26, pero el título lleva el 25 (día en que se generó).
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]), dia: '25-11-2026');

        $this->correr();

        $this->assertSame('2026-11-26', Publicacion::sole()->fecha_fijacion->toDateString());
        $this->assertSame('2026-11-26', EstadoFila::sole()->fecha_estado->toDateString());
    }

    public function test_prefijo_viejo_sin_resultados_manda_sus_casos_tambien_por_radicado(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        // Último estado el viernes 20: más de 3 días hábiles antes del jueves 26.
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['ultimo_estado_fecha' => '2026-11-20']);

        $r = $this->correr();

        $this->assertSame([$a->caso_id], $this->enviosA('recoleccion'));
        $this->assertSame(1, $r->prefijoSinResultados);
        $this->assertSame(1, $r->porRadicado);
    }

    public function test_prefijo_reciente_sin_estado_hoy_no_va_por_radicado(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['ultimo_estado_fecha' => '2026-11-23']); // lunes: 3 hábiles

        $r = $this->correr();

        Queue::assertNotPushed(RecolectarLote::class);
        $this->assertSame(0, $r->prefijoSinResultados);
    }

    public function test_juzgado_sin_formato_se_sigue_intentando_y_una_lectura_lo_limpia(): void
    {
        Queue::fake([RecolectarLote::class]);
        $a = $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, [
            'sin_formato' => true, 'sin_formato_desde' => now()->subDays(2), 'sin_formato_confirmado_at' => now()->subDay(),
        ]);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO ADMITE DEMANDA']]));

        $r = $this->correr();

        $fila = DespachoPortal::sole();
        $this->assertFalse($fila->sin_formato);
        $this->assertNull($fila->sin_formato_desde);
        $this->assertNull($fila->sin_formato_confirmado_at);
        $this->assertSame(1, EstadoFila::count());
        $this->assertSame([$a->caso_id], $this->enviosA('prioritaria'));
        // Mientras estuvo sin formato, sus casos también fueron por radicado.
        $this->assertSame([$a->caso_id], $this->enviosA('recoleccion'));
        $this->assertSame(1, $r->sinFormato);
    }

    public function test_sin_formato_vence_a_los_7_dias_sin_una_falla_que_lo_confirme(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, [
            'sin_formato' => true, 'sin_formato_desde' => now()->subDays(20), 'sin_formato_confirmado_at' => now()->subDays(8),
            'ultimo_estado_fecha' => '2026-11-25',
        ]);

        $r = $this->correr();

        $this->assertFalse(DespachoPortal::sole()->sin_formato);
        $this->assertSame(0, $r->sinFormato);
        Queue::assertNotPushed(RecolectarLote::class);
    }

    public function test_un_solo_candidato_de_otro_juzgado_queda_por_revisar(): void
    {
        Queue::fake([RecolectarLote::class]);
        $ejecucion = 'JUZGADO 002 CIVIL MUNICIPAL DE EJECUCION DE SENTENCIAS DE BARRANQUILLA';
        $prefEjecucion = 'juzgado municipal - civil ejecucion 002 barranquilla';
        // El proceso sigue con su juzgado de origen en CPNU; el de ejecución publica su estado
        // con los mismos 23 dígitos.
        $a = $this->instanciaSeguida(self::RAD_A, 'JUZGADO 002 CIVIL MUNICIPAL DE BARRANQUILLA');
        $this->instanciaSeguida(self::RAD_B, $ejecucion);
        $this->despachoPortal($ejecucion, $prefEjecucion);
        $this->publicar(8101, $this->estado([[self::RAD_A, '25/11/2026', 'AUTO AVOCA CONOCIMIENTO']],
            juzgado: 'Juzgado Municipal - Civil Ejecucion 002 Barranquilla'), $prefEjecucion);

        $this->correr();

        $fila = EstadoFila::sole();
        $this->assertSame(EstadoFila::POR_REVISAR, $fila->asignacion);
        $this->assertNull($fila->instancia_id);
        $this->assertSame('por_revisar', DB::table('caso_publicacion')->value('asignacion'));
        $this->assertSame([$a->caso_id], $this->enviosA('prioritaria'));
    }

    // ------------------------------------------------------------------ comando

    public function test_el_comando_imprime_solo_conteos_sin_radicados(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->instanciaSeguida(self::RAD_B, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()));

        $codigo = Artisan::call('procesalia:corrida-estados', ['--fecha' => '2026-11-26', '--inline' => true]);
        $salida = Artisan::output();

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('Juzgados consultados: 1', $salida);
        $this->assertStringContainsString('Estados encontrados: 1; leídos: 1; incompletos: 0', $salida);
        $this->assertStringContainsString('Filas de radicados seguidos: 2', $salida);
        $this->assertStringContainsString('Casos a la cola prioritaria: 2', $salida);
        $this->assertStringContainsString('Juzgados sin formato: 0', $salida);
        $this->assertStringContainsString('Juzgados sin prefijo: 0', $salida);
        $this->assertStringContainsString('Casos a revisión por radicado: 0', $salida);
        $this->assertStringContainsString('Juzgados con prefijo sin resultados: 0', $salida);
        $this->assertDoesNotMatchRegularExpression('/\d{21,}/', $salida);
        $this->assertStringNotContainsString(self::PREF_FAM9, $salida);
    }

    public function test_cada_corrida_queda_registrada_para_la_pagina_con_los_conteos_de_sus_trabajos(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->instanciaSeguida(self::RAD_B, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()));

        $this->correr();
        Carbon::setTestNow('2026-11-26 14:00:00'); // 09:00 Bogotá: nada nuevo
        $segunda = $this->correr();

        $hoy = ResumenCorrida::delDia('2026-11-26');
        $this->assertCount(2, $hoy);
        $this->assertSame([1, 1, 2, 2], [$hoy[0]->juzgados, $hoy[0]->estadosLeidos, $hoy[0]->filasSeguidas, $hoy[0]->casosPrioritaria]);
        $this->assertSame('2026-11-26T13:00:00+00:00', $hoy[0]->inicio);
        $this->assertSame([1, 0, 0], [$hoy[1]->juzgados, $hoy[1]->estadosLeidos, $hoy[1]->filasSeguidas]);
        $this->assertSame($segunda->corridaId, ResumenCorrida::ultima()?->corridaId);
        $this->assertSame([], ResumenCorrida::delDia('2026-11-25'));
    }

    public function test_corrida_encolada_suma_los_conteos_de_sus_trabajos_al_terminar(): void
    {
        Queue::fake();
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);

        $r = app(CorridaEstados::class)->ejecutar(Carbon::parse('2026-11-26', 'America/Bogota'));
        $this->assertSame(0, ResumenCorrida::ultima()?->estadosLeidos);
        ResumenCorrida::sumar($r->corridaId, 'estadosLeidos', 3);

        $this->assertSame(3, ResumenCorrida::ultima()?->estadosLeidos);
        $this->assertSame(3, ResumenCorrida::delDia('2026-11-26')[0]->estadosLeidos);
        $this->assertSame(1, ResumenCorrida::ultima()?->juzgados);
    }

    public function test_el_comando_sin_fecha_usa_hoy_en_bogota(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-11-27 03:00:00'); // aún 26 en Bogotá
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);

        Artisan::call('procesalia:corrida-estados'); // por defecto, a la cola

        $this->assertStringContainsString('2026-11-26', Artisan::output());
        Queue::assertPushedOn('estados', DescargarEstadoDespacho::class, fn ($j) => $j->dia === '2026-11-26');
    }
    // ------------------------------------------------------------------ resultado de cada juzgado en el día (verificación de las 09:00)

    private function resultadoDelDia(): ?string
    {
        return EstadosDelDia::de('2026-11-26', (int) DespachoPortal::sole()->id);
    }

    public function test_resultado_del_dia_estado_leido_y_se_conserva_en_las_corridas_siguientes(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8401, $this->estado($this->filasTipicas()));

        $this->correr();
        $this->assertSame(EstadosDelDia::LEIDO, $this->resultadoDelDia());

        $this->correr(); // nada nuevo
        $this->assertSame(EstadosDelDia::LEIDO, $this->resultadoDelDia());
    }

    public function test_resultado_del_dia_sin_estado_con_prefijo_reciente(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['ultimo_estado_fecha' => '2026-11-25']);

        $this->correr();

        $this->assertSame(EstadosDelDia::SIN_ESTADO, $this->resultadoDelDia());
    }

    public function test_resultado_del_dia_prefijo_viejo(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['ultimo_estado_fecha' => '2026-11-20']);

        $this->correr();

        $this->assertSame(EstadosDelDia::PREFIJO_VIEJO, $this->resultadoDelDia());
    }

    public function test_resultado_del_dia_sin_formato(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8402, ['Acta de reparto', 'Texto libre sin formato de Justicia XXI']);

        $this->correr();

        $this->assertSame(EstadosDelDia::SIN_FORMATO, $this->resultadoDelDia());
    }

    public function test_resultado_del_dia_fallido_si_la_busqueda_falla(): void
    {
        Queue::fake([RecolectarLote::class]);
        config(['fuentes.portal.reintentos' => 0]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['ultimo_estado_fecha' => '2026-11-25']);
        $this->busquedaFalla = true;

        $this->correr();

        $this->assertSame(EstadosDelDia::FALLIDO, $this->resultadoDelDia());
    }

    public function test_el_trabajo_del_juzgado_es_unico_por_juzgado_y_dia(): void
    {
        Queue::fake();

        dispatch(new DescargarEstadoDespacho(7, '2026-11-26'));
        dispatch(new DescargarEstadoDespacho(7, '2026-11-26')); // corrida siguiente con el anterior aún en cola
        dispatch(new DescargarEstadoDespacho(7, '2026-11-27'));
        dispatch(new DescargarEstadoDespacho(8, '2026-11-26'));

        Queue::assertPushed(DescargarEstadoDespacho::class, 3);
        $job = new DescargarEstadoDespacho(7, '2026-11-26');
        $this->assertSame('7:2026-11-26', $job->uniqueId());
        $this->assertSame(7200, $job->uniqueFor);
    }
}
