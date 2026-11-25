<?php

namespace Tests\Feature\Recoleccion;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Recoleccion\SondaFuentes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class VerificarFuentesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['fuentes.cpnu.pausa_ms' => 0, 'fuentes.portal.pausa_ms' => 0, 'fuentes.cpnu.reintento_ms' => 0, 'fuentes.portal.reintento_ms' => 0]);
    }

    private function fakeFuentes(mixed $cpnu, mixed $portal): void
    {
        Http::fake([
            'consultaprocesos.ramajudicial.gov.co*' => $cpnu,
            'publicacionesprocesales.ramajudicial.gov.co*' => $portal,
        ]);
    }

    public function test_el_radicado_de_control_por_defecto_es_sintetico_de_23_digitos(): void
    {
        $this->assertMatchesRegularExpression('/^\d{23}$/', (string) config('fuentes.monitor.radicado_control'));
        $this->assertSame(20, config('fuentes.monitor.timeout'));
    }

    public function test_respuesta_sin_resultados_es_exito(): void
    {
        $this->fakeFuentes(
            Http::response('{"Message":"No se encontraron registros"}', 404),
            Http::response('<html><body>0 resultados</body></html>', 200),
        );

        $sonda = app(SondaFuentes::class);

        $this->assertNull($sonda->probar('cpnu'));
        $this->assertNull($sonda->probar('portal'));
    }

    public function test_cpnu_200_con_lista_vacia_es_exito(): void
    {
        $this->fakeFuentes(
            Http::response(['tipoConsulta' => 'NumeroRadicacion', 'procesos' => [], 'parametros' => [], 'paginacion' => ['cantidadRegistros' => 0, 'registrosPagina' => 20, 'cantidadPaginas' => 0, 'pagina' => 1, 'paginas' => null]], 200),
            Http::response('<html><body>0 resultados</body></html>', 200),
        );

        $this->assertNull(app(SondaFuentes::class)->probar('cpnu'));
    }

    public function test_429_es_fallo_y_el_incidente_guarda_el_estado_http(): void
    {
        $this->fakeFuentes(Http::response('demasiadas', 429), Http::response('<html><body>0 resultados</body></html>', 200));

        $e = app(SondaFuentes::class)->probar('cpnu');
        $this->assertSame(429, $e->httpStatus);

        for ($i = 0; $i < 5; $i++) {
            $this->artisan('procesalia:verificar-fuentes')->assertSuccessful();
        }
        $this->assertSame(429, IncidenteFuente::sole()->ultimo_http_status);
    }

    public function test_error_interno_de_la_sonda_se_cuenta_y_no_es_fallo(): void
    {
        $this->app->instance(SondaFuentes::class, new class extends SondaFuentes
        {
            public function probar(string $fuente): ?ErrorFuente
            {
                throw new \RuntimeException('bug nuestro');
            }
        });
        Exceptions::fake();

        $this->artisan('procesalia:verificar-fuentes')->assertSuccessful();

        $e = EstadoFuente::where('fuente', 'cpnu')->first();
        $this->assertSame(1, $e->errores_internos_consecutivos);
        $this->assertSame(0, (int) $e->fallos_consecutivos);
    }

    public function test_5xx_conexion_y_formato_son_fallo(): void
    {
        $this->fakeFuentes(Http::response('error', 503), fn () => throw new ConnectionException('timeout'));
        $sonda = app(SondaFuentes::class);
        $this->assertSame(503, $sonda->probar('cpnu')->httpStatus);
        $this->assertStringContainsString('timeout', $sonda->probar('portal')->getMessage());
    }

    public function test_respuesta_ininteligible_es_fallo_de_formato(): void
    {
        $this->fakeFuentes(Http::response('esto no es json', 200), Http::response('<html></html>', 200));
        $sonda = app(SondaFuentes::class);

        $this->assertSame('formato', $sonda->probar('cpnu')->tipo);
        $this->assertSame('formato', $sonda->probar('portal')->tipo);
    }

    public function test_la_sonda_usa_el_timeout_configurado_sin_reintentos_y_restaura_la_configuracion(): void
    {
        config(['fuentes.monitor.timeout' => 7]);
        $vistos = [];
        Http::fake(function () use (&$vistos) {
            $vistos[] = [config('fuentes.cpnu.timeout'), config('fuentes.cpnu.reintentos')];

            return Http::response('x', 500);
        });

        app(SondaFuentes::class)->probar('cpnu');

        $this->assertSame([[7, 0]], $vistos);
        $this->assertSame(25, config('fuentes.cpnu.timeout'));
        $this->assertSame(2, config('fuentes.cpnu.reintentos'));
    }

    public function test_el_comando_registra_ambas_fuentes_y_al_quinto_fallo_abre_incidente(): void
    {
        $this->fakeFuentes(Http::response('error', 500), Http::response('<html><body>0 resultados</body></html>', 200));

        for ($i = 0; $i < 5; $i++) {
            $this->artisan('procesalia:verificar-fuentes')->assertSuccessful();
        }

        $this->assertSame(5, EstadoFuente::where('fuente', 'cpnu')->value('fallos_consecutivos'));
        $this->assertSame(5, EstadoFuente::where('fuente', 'portal')->value('exitos_consecutivos'));
        $this->assertSame(['cpnu'], IncidenteFuente::pluck('fuente')->all());
    }
}
