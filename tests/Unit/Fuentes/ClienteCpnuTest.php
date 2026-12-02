<?php

namespace Tests\Unit\Fuentes;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\Normaliza;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Fuentes\Cpnu\ProcesoPrivadoCpnu;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ClienteCpnuTest extends TestCase
{
    private const BASE = 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2';

    protected function setUp(): void
    {
        parent::setUp();
        config(['fuentes.cpnu.reintento_ms' => 0, 'fuentes.cpnu.pausa_ms' => 0]);
    }

    private function fx(string $n): string
    {
        return file_get_contents(base_path("tests/Fixtures/cpnu/{$n}.json"));
    }

    private function resp(string $n, int $status = 200)
    {
        return Http::response($this->fx($n), $status, ['Content-Type' => 'application/json']);
    }

    public function test_config_por_defecto(): void
    {
        $this->assertSame(self::BASE, config('fuentes.cpnu.base'));
        $this->assertSame(5000, (require config_path('fuentes.php'))['cpnu']['pausa_ms']);
        $this->assertSame(15, (require config_path('fuentes.php'))['cpnu']['enfriamiento_min']);
        $this->assertSame(10, (int) config('fuentes.cpnu.timeout_conexion'));
        $this->assertSame(25, (int) config('fuentes.cpnu.timeout'));
    }

    public function test_busca_dos_procesos_para_un_radicado(): void
    {
        Http::fake(['*/Procesos/Consulta/NumeroRadicacion*' => $this->resp('busqueda_dos_procesos')]);

        $r = app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100');

        $this->assertCount(2, $r);
        $this->assertSame(900001, $r[0]->idProceso);
        $this->assertSame('JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', $r[0]->despacho);
        $this->assertSame('2026-05-19', $r[0]->fechaUltimaActuacion);
        $this->assertNull($r[1]->fechaUltimaActuacion);
        $this->assertTrue($r[1]->esPrivado);
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'numero=05001310300120240000100')
            && str_contains($q->url(), 'SoloActivos=false') && str_contains($q->url(), 'pagina=1'));
    }

    public function test_busqueda_vacia_devuelve_lista_vacia(): void
    {
        Http::fake(['*' => $this->resp('busqueda_vacia')]);
        $this->assertSame([], app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100'));
    }

    public function test_busqueda_404_no_se_encontraron_devuelve_lista_vacia(): void
    {
        Http::fake(['*' => Http::response('{"Message":"No se encontraron procesos"}', 404)]);
        $this->assertSame([], app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100'));
    }

    public function test_busqueda_recorre_todas_las_paginas(): void
    {
        $p = fn (int $id, int $pag) => json_encode(['procesos' => [[
            'idProceso' => $id, 'idConexion' => 1, 'llaveProceso' => 'x', 'fechaProceso' => null,
            'fechaUltimaActuacion' => null, 'despacho' => 'D', 'departamento' => 'A',
            'sujetosProcesales' => '', 'esPrivado' => false, 'cantFilas' => 2,
        ]], 'paginacion' => ['cantidadRegistros' => 2, 'registrosPagina' => 1, 'cantidadPaginas' => 2, 'pagina' => $pag]]);
        Http::fake([
            '*pagina=1*' => Http::response($p(1, 1)),
            '*pagina=2*' => Http::response($p(2, 2)),
        ]);
        $r = app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100');
        $this->assertSame([1, 2], array_map(fn ($x) => $x->idProceso, $r));
    }

    public function test_detalle_normaliza(): void
    {
        Http::fake(['*/Proceso/Detalle/900001' => $this->resp('detalle')]);
        $d = app(ClienteCpnu::class)->detalle(900001);

        $this->assertSame('050013103001', $d->codDespachoCompleto);
        $this->assertSame('JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', $d->despacho);
        $this->assertSame('MAGISTRADO FICTICIO PEREZ', $d->ponente);
        $this->assertSame('Declarativo', $d->tipoProceso);
        $this->assertSame('Verbal', $d->claseProceso);
        $this->assertSame('Sin Subclase', $d->subclaseProceso);
        $this->assertSame('2026-05-19', $d->ultimaActualizacion);
    }

    public function test_detalle_404_es_error_http(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        try {
            app(ClienteCpnu::class)->detalle(1);
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame('http', $e->tipo);
        }
        Http::assertSentCount(1);
    }

    public function test_detalle_404_de_proceso_privado_es_proceso_privado(): void
    {
        Http::fake(['*' => $this->resp('detalle_privado_404', 404)]);
        try {
            app(ClienteCpnu::class)->detalle(1);
            $this->fail('Debía lanzar ProcesoPrivadoCpnu');
        } catch (ProcesoPrivadoCpnu $e) {
            $this->assertSame('http', $e->tipo);
            $this->assertSame(404, $e->httpStatus);
        }
        Http::assertSentCount(1);
    }

    public function test_busqueda_de_proceso_privado_con_nulos_y_cant_filas_negativa(): void
    {
        Http::fake(['*' => $this->resp('busqueda_privado')]);

        $r = app(ClienteCpnu::class)->buscarPorRadicado('08001311000120240000100');

        $this->assertCount(1, $r);
        $this->assertTrue($r[0]->esPrivado);
        $this->assertNull($r[0]->fechaProceso);
        $this->assertNull($r[0]->fechaUltimaActuacion);
        $this->assertSame('JUZGADO 001 DE FAMILIA DE BARRANQUILLA', $r[0]->despacho);
    }

    public function test_sujetos_colapsan_espacios_y_saltos(): void
    {
        Http::fake(['*/Proceso/Sujetos/900001*' => $this->resp('sujetos')]);
        $s = app(ClienteCpnu::class)->sujetos(900001);

        $this->assertCount(2, $s);
        $this->assertSame('ANA FICTICIA DE LA TORRE', $s[0]->nombreRazonSocial);
        $this->assertNull($s[0]->identificacion);
        $this->assertFalse($s[0]->esEmplazado);
        $this->assertSame('EMPRESA INVENTADA SAS', $s[1]->nombreRazonSocial);
        $this->assertSame('Demandado/accionado', $s[1]->tipoSujeto);
        $this->assertTrue($s[1]->esEmplazado);
    }

    private function fakeActuaciones(): void
    {
        Http::fake([
            '*/Proceso/Actuaciones/900001?pagina=1' => $this->resp('actuaciones_p1'),
            '*/Proceso/Actuaciones/900001?pagina=2' => $this->resp('actuaciones_p2'),
            '*/Proceso/Actuaciones/900001?pagina=3' => $this->resp('actuaciones_p3'),
        ]);
    }

    public function test_actuaciones_sin_id_conocido_trae_todas_en_orden_ascendente(): void
    {
        $this->fakeActuaciones();
        $res = app(ClienteCpnu::class)->actuacionesHasta(900001, null);
        $a = $res->actuaciones;
        $this->assertTrue($res->encontroConocido);

        $this->assertCount(90, $a);
        $this->assertSame(1001, $a[0]->idRegActuacion);
        $this->assertSame(1090, $a[89]->idRegActuacion);
        Http::assertSentCount(3);
    }

    public function test_actuaciones_corta_al_encontrar_el_id_conocido(): void
    {
        $this->fakeActuaciones();
        // pagina 1 = ids 1090..1051; pagina 2 = 1050..1011. Conocido 1045 no existe; usar 1060 (pagina 1).
        $res = app(ClienteCpnu::class)->actuacionesHasta(900001, 1060);
        $a = $res->actuaciones;
        $this->assertTrue($res->encontroConocido);

        $this->assertCount(30, $a);
        $this->assertSame(1061, $a[0]->idRegActuacion);
        $this->assertSame(1090, $a[29]->idRegActuacion);
        Http::assertSentCount(1);
    }

    public function test_devuelve_aparte_el_resto_de_la_pagina_donde_esta_el_conocido(): void
    {
        // CPNU ordena por fecha de la actuación: una registrada tarde con fecha vieja (3) queda debajo
        // de la última conocida (4), en la misma página.
        $mk = fn (int $id) => ['idRegActuacion' => $id, 'actuacion' => "A$id"];
        Http::fake([
            '*pagina=1*' => Http::response(['actuaciones' => [$mk(5), $mk(4), $mk(3), $mk(2)], 'paginacion' => ['cantidadPaginas' => 2]]),
            '*pagina=2*' => Http::response(['actuaciones' => [$mk(1)], 'paginacion' => ['cantidadPaginas' => 2]]),
        ]);

        $res = app(ClienteCpnu::class)->actuacionesHasta(1, 4);

        $this->assertSame([5], array_map(fn ($x) => $x->idRegActuacion, $res->actuaciones));
        $this->assertSame([2, 3], array_map(fn ($x) => $x->idRegActuacion, $res->restoPagina));
        Http::assertSentCount(1); // no pide la página siguiente
    }

    public function test_actuaciones_corta_en_pagina_posterior(): void
    {
        $this->fakeActuaciones();
        $a = app(ClienteCpnu::class)->actuacionesHasta(900001, 1030)->actuaciones;

        $this->assertCount(60, $a);
        $this->assertSame(1031, $a[0]->idRegActuacion);
        Http::assertSentCount(2);
    }

    public function test_actuacion_normaliza_campos(): void
    {
        $this->fakeActuaciones();
        $a = app(ClienteCpnu::class)->actuacionesHasta(900001, 1085)->actuaciones;
        $u = $a[count($a) - 1]; // id 1090, i=90
        $this->assertSame('00', $u->codRegla);
        $this->assertSame('2026-05-19', $u->fechaInicial);
        $this->assertNull($u->fechaFinal);
        $this->assertSame('2026-05-07', $u->fechaRegistro);
        $this->assertNull($u->anotacion);
        $this->assertTrue($u->conDocumentos);
        $this->assertSame('Auto Ordena 90', $u->actuacion);
    }

    public function test_reintenta_dos_veces_en_500_y_luego_200(): void
    {
        Http::fake(['*/Proceso/Detalle/*' => Http::sequence()
            ->push('', 500)->push('', 503)->push($this->fx('detalle'), 200)]);

        $d = app(ClienteCpnu::class)->detalle(900001);

        $this->assertSame('050013103001', $d->codDespachoCompleto);
        Http::assertSentCount(3);
    }

    public function test_500_persistente_es_error_http_tras_tres_intentos(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        try {
            app(ClienteCpnu::class)->detalle(1);
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame('http', $e->tipo);
        }
        Http::assertSentCount(3);
    }

    public function test_4xx_no_reintenta(): void
    {
        Http::fake(['*' => Http::response('', 403)]);
        $this->expectException(ErrorFuente::class);
        try {
            app(ClienteCpnu::class)->detalle(1);
        } finally {
            Http::assertSentCount(1);
        }
    }

    /** Una ruta con query propia no debe perderla (Guzzle la reemplaza si se pasa 'query' => []). */
    public function test_pedir_sin_query_conserva_la_query_de_la_ruta(): void
    {
        Http::fake(['*' => Http::response('{}', 200)]);
        $pedir = new \ReflectionMethod(ClienteCpnu::class, 'pedir');

        $pedir->invoke(app(ClienteCpnu::class), '/Proceso/Detalle/1?x=1');

        Http::assertSent(fn (Request $q) => $q->url() === self::BASE.'/Proceso/Detalle/1?x=1');
    }

    #[TestWith([403])]
    #[TestWith([429])]
    public function test_403_y_429_son_limitado_sin_reintento(int $status): void
    {
        Http::fake(['*' => Http::response('', $status)]);
        try {
            app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100');
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::LIMITADO, $e->tipo);
            $this->assertSame($status, $e->httpStatus);
        }
        Http::assertSentCount(1);
    }

    public function test_query_de_la_ruta_y_query_extra_se_combinan(): void
    {
        Http::fake(['*' => Http::response('{}', 200)]);
        $pedir = new \ReflectionMethod(ClienteCpnu::class, 'pedir');

        $pedir->invoke(app(ClienteCpnu::class), '/Proceso/Detalle/1?a=1', ['b' => 3]);

        Http::assertSent(function (Request $q) {
            parse_str((string) parse_url($q->url(), PHP_URL_QUERY), $query);

            return str_starts_with($q->url(), self::BASE.'/Proceso/Detalle/1?') && $query == ['a' => '1', 'b' => '3'];
        });
    }

    public function test_json_roto_es_error_formato(): void
    {
        Http::fake(['*' => Http::response('<html>no es json', 200)]);
        try {
            app(ClienteCpnu::class)->detalle(1);
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame('formato', $e->tipo);
            $this->assertSame('cpnu', $e->fuente);
        }
    }

    public function test_timeout_es_error_red_tras_reintentos(): void
    {
        $intentos = 0;
        Http::fake(['*' => function () use (&$intentos) {
            $intentos++;
            throw new ConnectionException('cURL error 28: timed out');
        }]);
        try {
            app(ClienteCpnu::class)->detalle(1);
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame('red', $e->tipo);
        }
        $this->assertSame(3, $intentos);
    }

    public function test_id_conocido_ausente_devuelve_todo_y_encontro_false(): void
    {
        $this->fakeActuaciones();
        $res = app(ClienteCpnu::class)->actuacionesHasta(900001, 5);
        $this->assertCount(90, $res->actuaciones);
        $this->assertFalse($res->encontroConocido);
    }

    public function test_actuaciones_se_deduplican_por_id(): void
    {
        $mk = fn (int $id) => ['idRegActuacion' => $id, 'actuacion' => "A$id"];
        Http::fake([
            '*pagina=1*' => Http::response(['actuaciones' => [$mk(3), $mk(2)], 'paginacion' => ['cantidadPaginas' => 2]]),
            '*pagina=2*' => Http::response(['actuaciones' => [$mk(2), $mk(1)], 'paginacion' => ['cantidadPaginas' => 2]]),
        ]);
        $a = app(ClienteCpnu::class)->actuacionesHasta(1, null)->actuaciones;
        $this->assertSame([1, 2, 3], array_map(fn ($x) => $x->idRegActuacion, $a));
    }

    public function test_tope_de_paginas_lanza_error_formato(): void
    {
        config(['fuentes.cpnu.max_paginas' => 2]);
        Http::fake(['*' => Http::response(['actuaciones' => [['idRegActuacion' => 1, 'actuacion' => 'A']], 'sujetos' => [['idRegSujeto' => 1]], 'procesos' => [['idProceso' => 1, 'llaveProceso' => 'x', 'despacho' => 'D']], 'paginacion' => ['cantidadPaginas' => 3]])]);
        foreach ([
            fn () => app(ClienteCpnu::class)->actuacionesHasta(1, null),
            fn () => app(ClienteCpnu::class)->sujetos(1),
            fn () => app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100'),
        ] as $f) {
            try {
                $f();
                $this->fail('Debía lanzar ErrorFuente');
            } catch (ErrorFuente $e) {
                $this->assertSame('formato', $e->tipo);
                $this->assertStringContainsString('demasiadas páginas', $e->getMessage());
            }
        }
    }

    public function test_pagina_vacia_corta_y_cantidad_paginas_ausente_es_una(): void
    {
        $n = 0;
        Http::fake(['*' => function () use (&$n) {
            $n++;

            return Http::response(['actuaciones' => $n === 1 ? [['idRegActuacion' => 1, 'actuacion' => 'A']] : [], 'paginacion' => ['cantidadPaginas' => 50]]);
        }]);
        $a = app(ClienteCpnu::class)->actuacionesHasta(1, null)->actuaciones;
        $this->assertCount(1, $a);
        $this->assertSame(2, $n);
    }

    public function test_cantidad_paginas_cero_se_trata_como_una(): void
    {
        Http::fake(['*' => Http::response(['sujetos' => [['idRegSujeto' => 1, 'tipoSujeto' => 'X', 'nombreRazonSocial' => 'N']], 'paginacion' => ['cantidadPaginas' => 0]])]);
        $this->assertCount(1, app(ClienteCpnu::class)->sujetos(1));
    }

    public function test_fecha_basura_es_error_formato_y_vacia_es_null(): void
    {
        Http::fake(['*' => Http::response(['actuaciones' => [['idRegActuacion' => 1, 'actuacion' => 'A', 'fechaActuacion' => 'ayer']], 'paginacion' => ['cantidadPaginas' => 1]])]);
        try {
            app(ClienteCpnu::class)->actuacionesHasta(1, null);
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame('formato', $e->tipo);
        }
        $this->assertNull(Normaliza::fecha('  '));
        $this->assertNull(Normaliza::fecha(null));
        $this->expectException(ErrorFuente::class);
        Normaliza::fecha('2026-02-31T00:00:00');
    }

    public function test_documentos_de_actuacion_devuelve_lista_normalizada(): void
    {
        Http::fake(['*/Proceso/DocumentosActuacion/555' => $this->resp('documentos_actuacion')]);

        $d = app(ClienteCpnu::class)->documentosActuacion(555);

        $this->assertCount(2, $d);
        $this->assertSame(7001, $d[0]->idRegDocumento);
        $this->assertSame('AUTO ADMITE DEMANDA.pdf', $d[0]->nombre);
        $this->assertSame('Auto que admite la demanda', $d[0]->descripcion);
        $this->assertSame('pdf', $d[0]->tipo);
        $this->assertSame('2026-05-19', $d[0]->fechaCarga);
        $this->assertNull($d[1]->descripcion);
        $this->assertNull($d[1]->tipo);
        $this->assertNull($d[1]->fechaCarga);
    }

    public function test_documentos_de_actuacion_lista_vacia_y_404(): void
    {
        Http::fake(['*' => Http::response('[]', 200, ['Content-Type' => 'application/json'])]);
        $this->assertSame([], app(ClienteCpnu::class)->documentosActuacion(1));

        Http::fake(['*' => Http::response('', 404)]);
        $this->assertSame([], app(ClienteCpnu::class)->documentosActuacion(1));
    }

    public function test_documentos_de_actuacion_formato_invalido(): void
    {
        Http::fake(['*' => Http::response('{"a":1}', 200, ['Content-Type' => 'application/json'])]);
        try {
            app(ClienteCpnu::class)->documentosActuacion(1);
            $this->fail('Debía lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }

        Http::fake(['*' => Http::response('[{"nombre":"x"}]', 200, ['Content-Type' => 'application/json'])]);
        $this->expectException(ErrorFuente::class);
        app(ClienteCpnu::class)->documentosActuacion(1);
    }

    public function test_url_descarga_no_hace_peticiones(): void
    {
        Http::fake();
        $this->assertSame(self::BASE.'/Descarga/Documento/7001', app(ClienteCpnu::class)->urlDescarga(7001));
        Http::assertNothingSent();
    }

    public function test_proceso_privado_por_texto(): void
    {
        $base = ['idProceso' => 1, 'llaveProceso' => 'x', 'despacho' => 'JUZGADO 1', 'esPrivado' => false];
        $this->assertFalse(ProcesoCpnu::desdeArray($base + ['sujetosProcesales' => 'Demandante: A'])->esPrivado);
        $this->assertTrue(ProcesoCpnu::desdeArray($base + ['sujetosProcesales' => 'Proceso  Privado'])->esPrivado);
        $this->assertTrue(ProcesoCpnu::desdeArray(['despacho' => 'proceso privado'] + $base)->esPrivado);
        $this->assertTrue(ProcesoCpnu::desdeArray(['esPrivado' => true] + $base)->esPrivado);
    }

    public function test_cambio_de_estructura_en_la_busqueda_es_error_de_formato(): void
    {
        Http::fake(['*' => Http::response(['procesos' => [5, 'x'], 'paginacion' => ['cantidadPaginas' => 1]], 200)]);

        try {
            app(ClienteCpnu::class)->buscarPorRadicado('05001310300120240000100');
            $this->fail('Se esperaba ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }
    }
}
