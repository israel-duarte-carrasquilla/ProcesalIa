<?php

namespace Tests\Unit\Fuentes;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ParserPortal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ParserPortalTest extends TestCase
{
    private function fx(string $n): string
    {
        return file_get_contents(__DIR__."/../../Fixtures/portal/{$n}.html");
    }

    public function test_parsea_pagina_de_busqueda(): void
    {
        $p = (new ParserPortal)->parsearBusqueda($this->fx('busqueda_p1'));

        $this->assertSame(3, $p['total']);
        $this->assertCount(2, $p['resultados']);
        $r = $p['resultados'][0];
        $this->assertSame(8100001, $r->fileEntryId);
        $this->assertSame('ESTADO 047 juzgado de circuito - civil 001 medellin_19-05-2026.pdf', $r->titulo);
        $this->assertSame('maria ejemplo prueba', $r->subidaPor);
        $this->assertSame('2026-05-18 14:17:00', $r->subidaAt->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $r->subidaAt->getTimezone()->getName());
        $this->assertStringContainsString('ESTADO No. 047', $r->extracto);
        $this->assertStringStartsWith('https://publicacionesprocesales.ramajudicial.gov.co/c/document_library/find_file_entry?', $r->urlVista);
        $this->assertStringContainsString('fileEntryId=8100001&inheritRedirect=true', $r->urlVista);
    }

    /** Producción 2026-11-25: 8 resultados, 2 de ellos "Artículo de contenido web" sin fileEntryId. */
    public function test_busqueda_mixta_acepta_articulos_de_contenido_web(): void
    {
        $p = (new ParserPortal)->parsearBusqueda($this->fx('busqueda_mixta'));

        $this->assertSame(8, $p['total']);
        $this->assertCount(8, $p['resultados']);
        $contenidos = array_values(array_filter($p['resultados'], fn ($r) => $r->esContenidoWeb));
        $this->assertCount(2, $contenidos);
        $this->assertSame(6, count(array_filter($p['resultados'], fn ($r) => $r->fileEntryId !== null && $r->assetEntryId === null)));

        [$a, $b] = $contenidos;
        $this->assertNull($a->fileEntryId);
        $this->assertSame(283215901, $a->assetEntryId);
        $this->assertSame('a:283215901', $a->clave());
        $this->assertSame('AVISO TUTELA 2026-00123 VINCULA A TERCEROS INDETERMINADOS', $a->titulo);
        $this->assertSame('pedro ficticio gomez', $a->subidaPor);
        $this->assertSame('2026-11-18 18:48:00', $a->subidaAt->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('informa la acción de tutela', $a->extracto);
        $this->assertStringStartsWith('https://publicacionesprocesales.ramajudicial.gov.co/web/publicaciones-procesales/search?', $a->urlVista);
        $this->assertStringContainsString('_assetEntryId=283215901&', $a->urlVista);
        // h6 sin <strong>: mismo resultado.
        $this->assertSame('pedro ficticio gomez', $b->subidaPor);
        $this->assertSame('2026-11-18 18:50:00', $b->subidaAt->format('Y-m-d H:i:s'));

        $doc = $p['resultados'][0];
        $this->assertFalse($doc->esContenidoWeb);
        $this->assertSame('f:8200001', $doc->clave());
        $this->assertSame('maria ejemplo prueba', $doc->subidaPor);
    }

    public function test_asset_entry_id_sin_type_content_es_error_de_formato(): void
    {
        $html = str_replace('_type=content', '_type=file', $this->fx('busqueda_mixta'));
        $this->expectException(ErrorFuente::class);
        (new ParserPortal)->parsearBusqueda($html);
    }

    public function test_resultado_con_file_entry_id_y_asset_entry_id_es_error_de_formato(): void
    {
        $html = str_replace('&amp;fileEntryId=8200001&amp;', '&amp;fileEntryId=8200001&amp;_x_assetEntryId=5&amp;_x_type=content&amp;', $this->fx('busqueda_mixta'));
        try {
            (new ParserPortal)->parsearBusqueda($html);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }
    }

    public function test_mes_septiembre_abreviado_y_hora_de_un_digito(): void
    {
        $r = (new ParserPortal)->parsearBusqueda($this->fx('busqueda_p2'))['resultados'][0];
        $this->assertSame('2026-09-02 19:05:00', $r->subidaAt->format('Y-m-d H:i:s'));
    }

    public function test_cero_resultados_y_mensaje_vacio(): void
    {
        $p = (new ParserPortal)->parsearBusqueda($this->fx('busqueda_vacia'));
        $this->assertSame(0, $p['total']);
        $this->assertSame([], $p['resultados']);
    }

    public function test_singular_un_resultado(): void
    {
        $html = str_replace('3 resultados', '1 resultado', $this->fx('busqueda_p2'));
        $this->assertSame(1, (new ParserPortal)->parsearBusqueda($html)['total']);
    }

    public function test_html_cambiado_es_error_de_formato(): void
    {
        try {
            (new ParserPortal)->parsearBusqueda($this->fx('busqueda_cambiada'));
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            $this->assertSame('portal', $e->fuente);
        }
    }

    public function test_html_sin_marcador_de_resultados_es_error_de_formato(): void
    {
        $this->expectException(ErrorFuente::class);
        (new ParserPortal)->parsearBusqueda('<html><body><h1>Mantenimiento</h1></body></html>');
    }

    #[DataProvider('titulosEstado')]
    public function test_estado_numero_y_fecha(string $titulo, ?string $numero, ?string $fecha): void
    {
        $p = new ParserPortal;
        $this->assertSame('estado', $p->clasificar($titulo));
        $this->assertSame($numero, $p->numeroEstado($titulo));
        $this->assertSame($fecha, $p->fechaFijacionDeEstado($titulo));
    }

    public static function titulosEstado(): array
    {
        return [
            'sufijo' => ['ESTADO 047 juzgado de circuito - familia 001 barranquilla_19-05-2026.pdf', '047', '2026-05-19'],
            'guiones' => ['Estado No. 72 - Viernes 31-Julio-2026.pdf', '72', '2026-07-31'],
            'larga y sufijo' => ['Estado No. 96 De Martes, 16 De Junio De 2026 tribunal superior sala civil-familia_16-06-2026.pdf', '96', '2026-06-16'],
            'del' => ['ESTADO No.77 DEL 04 DE NOVIEMBRE DE 2026.pdf', '77', '2026-11-04'],
            'fecha' => ['ESTADO 062 FECHA 11 SEPTIEMBRE DE 2026.pdf', '062', '2026-09-11'],
            'mes primero' => ['ESTADO 126 NOVIEMBRE 24 DE 2026.pdf', '126', '2026-11-24'],
            'sin fecha' => ['Estado No.166.pdf', '166', null],
        ];
    }

    public function test_fecha_imposible_es_null(): void
    {
        $this->assertNull((new ParserPortal)->fechaFijacionDeEstado('ESTADO 01 31 DE FEBRERO DE 2026.pdf'));
    }

    public function test_numero_estado_de_titulo_que_no_es_estado(): void
    {
        $this->assertNull((new ParserPortal)->numeroEstado('AUTO 05001310300120240000100.pdf'));
    }

    public function test_clasifica_providencia_por_radicado_o_palabras(): void
    {
        $p = new ParserPortal;
        $rad = '05001310300120240000100';
        $this->assertSame('providencia', $p->clasificar("AUTO {$rad}.pdf", null, $rad));
        $this->assertSame('providencia', $p->clasificar('memorial.pdf', 'proceso 2024-00001 del juzgado', $rad));
        $this->assertSame('providencia', $p->clasificar('Sentencia primera instancia.pdf'));
        $this->assertSame('providencia', $p->clasificar('DECISIÓN', 'El juzgado RESUELVE lo siguiente'));
        $this->assertSame('providencia', $p->clasificar('Mandamiento de pago.pdf'));
        $this->assertSame('otro', $p->clasificar('Constancia memorial.pdf', 'texto sin relación', $rad));
        $this->assertSame('otro', $p->clasificar('Circular 12.pdf'));
        $this->assertSame('estado', $p->clasificar('  estado no. 5.pdf', "sentencia {$rad}", $rad));
    }

    public function test_clasificar_no_confunde_palabras_parciales(): void
    {
        $this->assertSame('otro', (new ParserPortal)->clasificar('Autobús municipal.pdf'));
    }

    private function lista(string $href, string $total = '1 resultado'): string
    {
        return '<html><body><div>'.$total.'</div><ul class="list-group"><li class="list-group-item"><div class="autofit-col-expand">'
            .'<h4><a href="'.$href.'">Titulo</a></h4></div></li></ul></body></html>';
    }

    public function test_file_entry_id_con_namespace_y_codificado(): void
    {
        $p = new ParserPortal;
        $a = $p->parsearBusqueda($this->lista('/c/x?_com_liferay_document_library_web_portlet_DLPortlet_fileEntryId=555&amp;p_l_id=1'))['resultados'][0];
        $this->assertSame(555, $a->fileEntryId);
        $b = $p->parsearBusqueda($this->lista('/c/x?a=1&amp;fileEntryId%3D777'))['resultados'][0];
        $this->assertSame(777, $b->fileEntryId);
    }

    public function test_file_entry_id_prefiere_el_directo_sobre_el_de_la_redireccion(): void
    {
        $href = '/c/x?noSuchEntryRedirect=https%3A%2F%2Fx%2Fview%3Fa%3D1%26fileEntryId%3D999&amp;fileEntryId=123';
        $this->assertSame(123, (new ParserPortal)->parsearBusqueda($this->lista($href))['resultados'][0]->fileEntryId);
        $solo = '/c/x?noSuchEntryRedirect=https%3A%2F%2Fx%2Fview%3Fa%3D1%26fileEntryId%3D999';
        $this->assertSame(999, (new ParserPortal)->parsearBusqueda($this->lista($solo))['resultados'][0]->fileEntryId);
    }

    public function test_url_vista_relativa_con_y_sin_barra(): void
    {
        $p = new ParserPortal;
        $this->assertSame('https://publicacionesprocesales.ramajudicial.gov.co/c/x?fileEntryId=1',
            $p->parsearBusqueda($this->lista('/c/x?fileEntryId=1'))['resultados'][0]->urlVista);
        $this->assertSame('https://publicacionesprocesales.ramajudicial.gov.co/c/x?fileEntryId=1',
            $p->parsearBusqueda($this->lista('c/x?fileEntryId=1'))['resultados'][0]->urlVista);
    }

    public function test_url_vista_de_otro_host_es_error_de_formato(): void
    {
        foreach (['https://evil.example/c/x?fileEntryId=1', '//evil.example/c/x?fileEntryId=1', 'https://publicacionesprocesales.ramajudicial.gov.co.evil.example/x?fileEntryId=1', 'javascript:alert(1)?fileEntryId=1'] as $href) {
            try {
                (new ParserPortal)->parsearBusqueda($this->lista($href));
                $this->fail("Debió rechazar {$href}");
            } catch (ErrorFuente $e) {
                $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            }
        }
    }

    public function test_pdf_de_vista_solo_del_host_del_portal(): void
    {
        $p = new ParserPortal;
        $html = '<a href="https://evil.example/documents/1/2/a.pdf/u?version=1.0">x</a>'
            .'<a href="//evil.example/documents/1/2/b.pdf/u">y</a>'
            .'<a href="https://publicacionesprocesales.ramajudicial.gov.co/documents/1/2/c.pdf/u?version=1.0&amp;previewFileIndex=1&amp;t=5">z</a>';
        $this->assertSame('https://publicacionesprocesales.ramajudicial.gov.co/documents/1/2/c.pdf/u?version=1.0&t=5', $p->pdfDeVista($html));
        $this->assertNull($p->pdfDeVista('<a href="https://evil.example/documents/1/2/a.pdf/u">x</a>'));
    }

    public function test_pdf_de_vista_quita_preview_codificado_o_al_inicio(): void
    {
        $p = new ParserPortal;
        $base = 'https://publicacionesprocesales.ramajudicial.gov.co/documents/1/2/c.pdf/u';
        $this->assertSame("{$base}?version=1.0", $p->pdfDeVista('<a href="/documents/1/2/c.pdf/u?version=1.0&previewFileIndex%3D1">z</a>'));
        $this->assertSame("{$base}?version=1.0", $p->pdfDeVista('<a href="/documents/1/2/c.pdf/u?previewFileIndex=1&version=1.0">z</a>'));
        $this->assertSame("{$base}?version=1.0", $p->pdfDeVista('<a href="/documents/1/2/c.pdf/u?version=1.0%26previewFileIndex%3D1">z</a>'));
        $this->assertSame($base, $p->pdfDeVista('<a href="/documents/1/2/c.pdf/u?previewFileIndex=1">z</a>'));
    }

    public function test_solo_cuenta_resultados_dentro_de_la_lista(): void
    {
        $html = '<html><body><div>2 resultados</div><ul class="menu"><li class="list-group-item"><h4><a href="/x?fileEntryId=1">Menu</a></h4></li></ul></body></html>';
        $this->expectException(ErrorFuente::class);
        (new ParserPortal)->parsearBusqueda($html);
    }

    public function test_pagina_posterior_con_total_y_sin_resultados_es_fin(): void
    {
        $html = $this->fx('busqueda_cambiada');
        $this->assertSame([], (new ParserPortal)->parsearBusqueda($html, true)['resultados']);
    }

    #[DataProvider('variantesNumero')]
    public function test_numero_estado_variantes(string $titulo, string $numero): void
    {
        $this->assertSame($numero, (new ParserPortal)->numeroEstado($titulo));
    }

    public static function variantesNumero(): array
    {
        return [['ESTADO Nro. 12 x.pdf', '12'], ['Estado N° 13.pdf', '13'], ['Estado Nº14.pdf', '14'], ['Estado No 15.pdf', '15'], ['ESTADO 016.pdf', '016']];
    }

    public function test_mes_con_dia_de_semana_acentuado(): void
    {
        $this->assertSame('2026-08-05', (new ParserPortal)->fechaFijacionDeEstado('Estado No. 12 - Miércoles 05 de Agosto de 2026.pdf'));
    }
}
