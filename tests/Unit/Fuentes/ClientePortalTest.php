<?php

namespace Tests\Unit\Fuentes;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClientePortalTest extends TestCase
{
    private const RAD = '05001310300120240000100';

    protected function setUp(): void
    {
        parent::setUp();
        config(['fuentes.portal.reintento_ms' => 0, 'fuentes.portal.pausa_ms' => 0, 'fuentes.portal.delta' => 2]);
    }

    private function fx(string $n): string
    {
        return file_get_contents(base_path("tests/Fixtures/portal/{$n}.html"));
    }

    private function html(string $n, int $status = 200)
    {
        return Http::response($this->fx($n), $status, ['Content-Type' => 'text/html']);
    }

    private function resultado(string $url = 'https://publicacionesprocesales.ramajudicial.gov.co/c/document_library/find_file_entry?fileEntryId=1'): ResultadoPortal
    {
        return new ResultadoPortal(1, 't', null, null, null, $url);
    }

    public function test_config_por_defecto(): void
    {
        $c = (require config_path('fuentes.php'))['portal'];
        $this->assertSame(45, $c['timeout']);
        $this->assertSame(50, $c['max_paginas']);
        $this->assertSame(20, $c['delta']);
        $this->assertSame(500, $c['pausa_ms']);
        $this->assertSame('https://publicacionesprocesales.ramajudicial.gov.co', $c['base']);
    }

    public function test_recorre_todas_las_paginas(): void
    {
        Http::fake(function (Request $req) {
            return str_contains($req->url(), 'start=2') ? $this->html('busqueda_p2') : $this->html('busqueda_p1');
        });

        $r = app(ClientePortal::class)->buscar(self::RAD);

        $this->assertSame([8100001, 8100002, 8100003], array_map(fn ($x) => $x->fileEntryId, $r));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $q) => str_contains($q->url(), '/web/publicaciones-procesales/search?')
            && str_contains($q->url(), 'q='.self::RAD) && str_contains($q->url(), 'delta=2') && str_contains($q->url(), 'start=1'));
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'start=2'));
    }

    public function test_se_detiene_en_pagina_vacia_y_deduplica(): void
    {
        Http::fake(function (Request $req) {
            return str_contains($req->url(), 'start=1') ? $this->html('busqueda_p1') : $this->html('busqueda_vacia');
        });

        $r = app(ClientePortal::class)->buscar(self::RAD);

        $this->assertCount(2, $r);
        Http::assertSentCount(2);
    }

    public function test_busqueda_mixta_con_contenido_web_no_es_error_de_formato(): void
    {
        config(['fuentes.portal.delta' => 20]);
        Http::fake(['*' => $this->html('busqueda_mixta')]);

        $r = app(ClientePortal::class)->buscar(self::RAD);

        $this->assertCount(8, $r);
        $this->assertSame(['a:283215901', 'a:283215902'], array_values(array_map(fn ($x) => $x->clave(), array_filter($r, fn ($x) => $x->esContenidoWeb))));
        Http::assertSentCount(1);
    }

    public function test_cero_resultados(): void
    {
        Http::fake(['*' => $this->html('busqueda_vacia')]);
        $this->assertSame([], app(ClientePortal::class)->buscar(self::RAD));
        Http::assertSentCount(1);
    }

    /** Estructura real del portal (2026-11-25): etiqueta en inglés, mensaje de vacío y un li plantilla vacío. */
    public function test_pagina_vacia_real_del_portal_es_cero_resultados(): void
    {
        Http::fake(['*' => $this->html('busqueda_vacia_real')]);
        $this->assertSame([], app(ClientePortal::class)->buscar(self::RAD));
        Http::assertSentCount(1);
    }

    public function test_html_cambiado_es_error_de_formato(): void
    {
        Http::fake(['*' => $this->html('busqueda_cambiada')]);
        try {
            app(ClientePortal::class)->buscar(self::RAD);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }
    }

    public function test_tope_de_paginas(): void
    {
        config(['fuentes.portal.max_paginas' => 1]);
        Http::fake(['*' => $this->html('busqueda_p1')]);
        try {
            app(ClientePortal::class)->buscar(self::RAD);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            $this->assertSame('portal', $e->fuente);
        }
    }

    public function test_reintenta_5xx_y_luego_funciona(): void
    {
        Http::fakeSequence()->push('error', 503)->push($this->fx('busqueda_vacia'), 200);
        $this->assertSame([], app(ClientePortal::class)->buscar(self::RAD));
        Http::assertSentCount(2);
    }

    public function test_4xx_no_se_reintenta(): void
    {
        Http::fake(['*' => Http::response('no', 404)]);
        try {
            app(ClientePortal::class)->buscar(self::RAD);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::HTTP, $e->tipo);
            $this->assertSame('portal', $e->fuente);
        }
        Http::assertSentCount(1);
    }

    public function test_error_de_red(): void
    {
        $n = 0;
        Http::fake(function () use (&$n) {
            $n++;
            throw new ConnectionException('timeout');
        });
        try {
            app(ClientePortal::class)->buscar(self::RAD);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::RED, $e->tipo);
            $this->assertSame('portal', $e->fuente);
        }
        $this->assertSame(3, $n);
    }

    public function test_url_pdf_ignora_imagenes_y_quita_preview(): void
    {
        Http::fake(['*' => $this->html('vista')]);

        $u = app(ClientePortal::class)->urlPdf($this->resultado());

        $this->assertSame('https://publicacionesprocesales.ramajudicial.gov.co/documents/6098902/221653199/ESTADO%20047%20ejemplo_19-05-2026.pdf/84227bfd-0000-1111-2222-333333333333?version=1.0&t=1778431547137', $u);
    }

    /** Producción (2026-11-25): Guzzle reemplazaba la query de la URL con la de 'query' aunque fuera []. */
    public function test_url_pdf_conserva_la_query_de_la_url_de_vista(): void
    {
        Http::fake(['*' => $this->html('vista')]);
        $vista = 'https://publicacionesprocesales.ramajudicial.gov.co/c/document_library/find_file_entry?p_l_id=123456&fileEntryId=7654321';

        app(ClientePortal::class)->urlPdf($this->resultado($vista));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $q) => $q->url() === $vista
            && str_contains($q->url(), 'fileEntryId=7654321') && str_contains($q->url(), 'p_l_id=123456'));
    }

    public function test_query_de_la_url_y_query_extra_se_combinan(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $pedir = new \ReflectionMethod(ClientePortal::class, 'pedir');

        $pedir->invoke(app(ClientePortal::class), 'https://publicacionesprocesales.ramajudicial.gov.co/web/x?a=1', ['b' => 3]);

        Http::assertSent(function (Request $q) {
            parse_str((string) parse_url($q->url(), PHP_URL_QUERY), $query);

            return str_starts_with($q->url(), 'https://publicacionesprocesales.ramajudicial.gov.co/web/x?') && $query == ['a' => '1', 'b' => '3'];
        });
    }

    public function test_url_pdf_decodifica_escapes_js(): void
    {
        Http::fake(['*' => $this->html('vista_escapada')]);

        $u = app(ClientePortal::class)->urlPdf($this->resultado());

        $this->assertSame('https://publicacionesprocesales.ramajudicial.gov.co/documents/6098902/221653199/AUTO%20ejemplo.pdf/84227bfd-0000-1111-2222-333333333333?version=1.0&t=1778431547137', $u);
    }

    public function test_url_pdf_solo_imagenes_es_null(): void
    {
        Http::fake(['*' => $this->html('vista_solo_imagenes')]);
        $this->assertNull(app(ClientePortal::class)->urlPdf($this->resultado()));
    }

    public function test_sin_total_y_tope_alcanzado_es_error_de_formato(): void
    {
        config(['fuentes.portal.max_paginas' => 2]);
        $sinTotal = preg_replace('#<div class="search-total-label">.*?</div>#', '', $this->fx('busqueda_p1'));
        Http::fake(['*' => Http::response($sinTotal, 200)]);
        try {
            app(ClientePortal::class)->buscar(self::RAD);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }
    }

    public function test_sin_total_termina_en_pagina_vacia(): void
    {
        $sinTotal = preg_replace('#<div class="search-total-label">.*?</div>#', '', $this->fx('busqueda_p1'));
        Http::fake(function (Request $req) use ($sinTotal) {
            return str_contains($req->url(), 'start=1') ? Http::response($sinTotal, 200) : $this->html('busqueda_vacia');
        });
        $this->assertCount(2, app(ClientePortal::class)->buscar(self::RAD));
    }

    public function test_pagina_posterior_con_total_y_sin_resultados_devuelve_lo_acumulado(): void
    {
        Http::fake(function (Request $req) {
            return str_contains($req->url(), 'start=1') ? $this->html('busqueda_p1') : $this->html('busqueda_cambiada');
        });
        $this->assertCount(2, app(ClientePortal::class)->buscar(self::RAD));
    }

    public function test_url_de_vista_fuera_del_portal_no_se_acepta(): void
    {
        $html = str_replace('https://publicacionesprocesales.ramajudicial.gov.co/c/document_library', 'https://evil.example/c/document_library', $this->fx('busqueda_p1'));
        Http::fake(['*' => Http::response($html, 200)]);
        try {
            app(ClientePortal::class)->buscar(self::RAD);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }
        Http::assertSentCount(1);
    }
}
