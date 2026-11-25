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
use App\Models\Caso;
use App\Models\Revision;
use App\Recoleccion\PlanificadorRecoleccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Producción 2026-11-25: ráfaga de HTTP 403 de CPNU durante la primera carga. */
class LimiteCpnuTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R1 = '05001310300120240000100';

    private const R2 = '05001310300120240000200';

    private const R3 = '05001310300120240000300';

    private const R3B = '05001310300120240000301';

    private PortalFalso $portal;

    /** @var array<string, int> respuestas por radicado buscado en CPNU */
    private array $estadoBusqueda = [];

    /** @var (callable(Request): mixed)|null respuesta de CPNU a medida de la prueba */
    private $responder = null;

    /** Búsqueda: 200 sin procesos, o el estado de $estadoBusqueda para ese radicado. */
    private function porBusqueda(Request $req)
    {
        if (preg_match('/numero=(\d{23})/', $req->url(), $m)) {
            $status = $this->estadoBusqueda[$m[1]] ?? 200;

            return $status === 200
                ? Http::response(['tipoConsulta' => 'NumeroRadicacion', 'procesos' => [], 'parametros' => [], 'paginacion' => ['cantidadPaginas' => 1]], 200)
                : Http::response('', $status);
        }

        return Http::response('', 404);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        config(['fuentes.cpnu.pausa_ms' => 0, 'fuentes.cpnu.reintento_ms' => 0, 'fuentes.cpnu.enfriamiento_min' => 15]);
        $this->portal = new PortalFalso;
        $this->app->instance(ClientePortal::class, $this->portal);
        Http::fake(fn (Request $req) => ($this->responder ?? $this->porBusqueda(...))($req));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function caso(string ...$radicados): Caso
    {
        $org = $this->organizacionActiva('Org '.$radicados[0]);
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        foreach ($radicados as $r) {
            $this->seguir($org, $admin, $r);
        }

        return Caso::where('radicado_base', substr($radicados[0], 0, 21))->firstOrFail();
    }

    private function lote(Caso ...$casos): void
    {
        (new RecolectarLote(array_map(fn (Caso $c) => $c->id, $casos), ['cpnu', 'portal']))->handle(app(PlanificadorRecoleccion::class));
    }

    private function pedidasCpnu(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'consultaprocesos'))->count();
    }

    public function test_un_403_a_mitad_del_lote_detiene_las_peticiones_a_cpnu(): void
    {
        $c1 = $this->caso(self::R1);
        $c2 = $this->caso(self::R2);
        $c3 = $this->caso(self::R3, self::R3B);
        $this->estadoBusqueda[self::R2] = 403;

        $this->lote($c1, $c2, $c3);

        // R1 (200) y R2 (403, sin reintento). Nada más.
        $this->assertSame(2, $this->pedidasCpnu());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), self::R3));

        $rev2 = Revision::where('caso_id', $c2->id)->where('fuente', 'cpnu')->sole();
        $this->assertSame('error', $rev2->resultado);
        $this->assertSame('limitado', $rev2->error_tipo);

        $rev3 = Revision::where('caso_id', $c3->id)->where('fuente', 'cpnu')->sole();
        $this->assertSame('error', $rev3->resultado);
        $this->assertSame('limitado', $rev3->error_tipo);
        $this->assertStringContainsString('omitido por límite de CPNU', $rev3->error_mensaje);

        // El portal sigue para todos.
        $this->assertCount(4, $this->portal->llamadasDe('buscar'));
        $this->assertSame(3, Revision::where('fuente', 'portal')->count());

        $hasta = Cache::get('cpnu-limitado-hasta');
        $this->assertNotNull($hasta);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->getTimestamp(), Carbon::parse($hasta)->getTimestamp(), 5);
    }

    public function test_429_tambien_es_limite(): void
    {
        $c1 = $this->caso(self::R1, '05001310300120240000101');
        $this->estadoBusqueda[self::R1] = 429;

        $this->lote($c1);

        $this->assertSame(1, $this->pedidasCpnu());
        $rev = Revision::where('fuente', 'cpnu')->sole();
        $this->assertSame('limitado', $rev->error_tipo);
        $this->assertStringContainsString('05001310300120240000101: omitido por límite de CPNU', $rev->error_mensaje);
    }

    public function test_el_siguiente_lote_respeta_el_enfriamiento_y_el_portal_sigue(): void
    {
        $c1 = $this->caso(self::R1);
        $c2 = $this->caso(self::R2);
        $this->estadoBusqueda[self::R1] = 403;
        $this->lote($c1);
        $this->assertSame(1, $this->pedidasCpnu());

        // Siguiente lote, dentro del enfriamiento: nada a CPNU, el portal sí.
        Carbon::setTestNow(now()->addMinutes(10));
        $this->lote($c2);
        $this->assertSame(1, $this->pedidasCpnu());
        $this->assertSame(['buscar:'.self::R1, 'buscar:'.self::R2], $this->portal->llamadasDe('buscar'));

        // Vencido el enfriamiento, CPNU vuelve.
        Carbon::setTestNow(now()->addMinutes(6));
        $this->lote($c2);
        $this->assertSame(2, $this->pedidasCpnu());
    }

    public function test_el_comando_manual_salta_cpnu_durante_el_enfriamiento(): void
    {
        $this->caso(self::R1);
        Cache::put('cpnu-limitado-hasta', now()->addMinutes(15), now()->addMinutes(15));

        $this->artisan('procesalia:recolectar', ['radicado' => self::R1])
            ->expectsOutputToContain('límite')
            ->assertSuccessful();

        $this->assertSame(0, $this->pedidasCpnu());
        $this->assertSame(['buscar:'.self::R1], $this->portal->llamadasDe('buscar'));
    }

    public function test_403_en_una_consulta_secundaria_tambien_detiene_cpnu(): void
    {
        $c1 = $this->caso(self::R1, '05001310300120240000101');
        $this->responder = function (Request $req) {
            if (str_contains($req->url(), 'numero=')) {
                return Http::response(['procesos' => [[
                    'idProceso' => 900201, 'idConexion' => 1, 'llaveProceso' => self::R1, 'fechaProceso' => '2024-02-01T00:00:00',
                    'fechaUltimaActuacion' => '2026-11-20T00:00:00', 'despacho' => 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN',
                    'departamento' => 'ANTIOQUIA', 'sujetosProcesales' => 'Demandante: A', 'esPrivado' => false, 'cantFilas' => 1,
                ]], 'paginacion' => ['cantidadPaginas' => 1]], 200);
            }

            return Http::response('', 403); // Detalle
        };

        $this->lote($c1);

        // Búsqueda de R1 y su Detalle (403). La búsqueda del segundo radicado no se hace.
        $this->assertSame(2, $this->pedidasCpnu());
        $rev = Revision::where('fuente', 'cpnu')->sole();
        $this->assertSame('error', $rev->resultado);
        $this->assertSame('limitado', $rev->error_tipo);
        $this->assertStringContainsString('omitido por límite de CPNU', $rev->error_mensaje);
    }
}
