<?php

namespace Tests\Feature\Recoleccion;

use App\Jobs\DescargarEstadoDespacho;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\EstadoFila;
use App\Models\Publicacion;
use App\Recoleccion\CorridaEstados;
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

    private function consulta(string $prefijo = self::PREF_FAM9): string
    {
        return '"'.$prefijo.'_'.self::DIA.'"';
    }

    /** Publica en el portal falso un estado (búsqueda exacta + PDF). */
    private function publicar(int $id, array $lineas, string $prefijo = self::PREF_FAM9, string $titulo = ''): void
    {
        $this->busquedas[$this->consulta($prefijo)][] = [$id, $titulo !== '' ? $titulo : $prefijo.'_'.self::DIA.' ('.count($this->busquedas[$this->consulta($prefijo)] ?? []) + 1 .').pdf'];
        $this->pdfs[$id] = self::pdf($lineas);
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $filas */
    private function estado(array $filas, string $numero = '203', ?int $registros = null): array
    {
        return self::lineasEstado(self::JUZGADO_FAM9, $numero, self::ENCABEZADO, $filas, $registros);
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

        Queue::assertPushedOn('recoleccion', DescargarEstadoDespacho::class, fn ($j) => $j->dia === '2026-11-26');
        Queue::assertPushed(DescargarEstadoDespacho::class, 1);
        $esperados = [$civ->caso_id, $sf->caso_id, $sinDespacho->caso_id];
        sort($esperados);
        $this->assertSame($esperados, $this->enviosA('recoleccion'));
        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => ! $j->prioritaria && $j->fuentes === ['cpnu', 'portal']);
        $this->assertSame(1, $r->juzgados);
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
        $this->assertSame([
            '"juzgado 009 familia barranquilla_'.self::DIA.'"',
            '"otro prefijo viejo_'.self::DIA.'"',
            $this->consulta(),
        ], $consultas);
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
        $this->assertSame([$a->caso_id], $this->enviosA('recoleccion'));
        $this->assertSame(0, EstadoFila::count());
        $this->assertNull(Publicacion::first()?->estado_leido_at);
        $this->assertSame(1, $r->sinFormato);
        $this->assertSame(1, $r->porRadicado);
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

    // ------------------------------------------------------------------ comando

    public function test_el_comando_imprime_solo_conteos_sin_radicados(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->instanciaSeguida(self::RAD_B, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->publicar(8101, $this->estado($this->filasTipicas()));

        $codigo = Artisan::call('procesalia:corrida-estados', ['--fecha' => '2026-11-26']);
        $salida = Artisan::output();

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('Juzgados consultados: 1', $salida);
        $this->assertStringContainsString('Estados encontrados: 1; leídos: 1; incompletos: 0', $salida);
        $this->assertStringContainsString('Filas de radicados seguidos: 2', $salida);
        $this->assertStringContainsString('Casos a la cola prioritaria: 2', $salida);
        $this->assertStringContainsString('Juzgados sin formato: 0', $salida);
        $this->assertStringContainsString('Juzgados sin prefijo: 0', $salida);
        $this->assertStringContainsString('Casos a revisión por radicado: 0', $salida);
        $this->assertDoesNotMatchRegularExpression('/\d{21,}/', $salida);
        $this->assertStringNotContainsString(self::PREF_FAM9, $salida);
    }

    public function test_el_comando_sin_fecha_usa_hoy_en_bogota(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-11-27 03:00:00'); // aún 26 en Bogotá
        $this->instanciaSeguida(self::RAD_A, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);

        Artisan::call('procesalia:corrida-estados', ['--en-cola' => true]);

        $this->assertStringContainsString('2026-11-26', Artisan::output());
        Queue::assertPushed(DescargarEstadoDespacho::class, fn ($j) => $j->dia === '2026-11-26');
    }
}
