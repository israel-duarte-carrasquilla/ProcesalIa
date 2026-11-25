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
}
