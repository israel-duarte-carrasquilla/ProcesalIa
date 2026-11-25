<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Recoleccion\DespachadorNovedades;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Bandeja de salida transaccional: ningún evento se pierde si algo falla después de confirmar. */
class NovedadesPendientesTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private function casoConUnaActuacion(): array
    {
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), self::R00);
        $cpnu = new CpnuFalso;
        $cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00)];
        $cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
        $cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];

        return [Caso::firstOrFail(), $cpnu];
    }

    public function test_la_novedad_se_guarda_en_la_transaccion_y_sobrevive_a_una_falla_posterior(): void
    {
        Exceptions::fake();
        [$caso, $cpnu] = $this->casoConUnaActuacion();
        // Falla al emitir, después de confirmar la transacción de CPNU.
        Event::listen(ActuacionNueva::class, fn () => throw new RuntimeException('listener caído'));

        app(ReconciliadorCaso::class)->recolectar($caso, $cpnu, new PortalFalso);

        $actuacionId = Actuacion::firstOrFail()->id;
        $fila = DB::table('novedades_pendientes')->where('tipo', ActuacionNueva::class)->first();
        $this->assertNotNull($fila);
        $this->assertNull($fila->despachada_at);
        $this->assertSame(1, (int) $fila->intentos);
        $this->assertStringContainsString('listener caído', $fila->ultimo_error);
        // MySQL reordena las claves de una columna JSON: se compara sin depender del orden.
        $payload = json_decode($fila->payload, true);
        ksort($payload);
        $this->assertSame(['actuacionId' => $actuacionId, 'cargaInicial' => true, 'esFijacionEstado' => false], $payload);
        // La instancia sí se despachó.
        $this->assertNotNull(DB::table('novedades_pendientes')->where('tipo', InstanciaNueva::class)->value('despachada_at'));

        Event::fake([ActuacionNueva::class, InstanciaNueva::class]);
        $despachador = app(DespachadorNovedades::class);
        $this->assertSame(1, $despachador->despacharPendientes(100));
        Event::assertDispatchedTimes(ActuacionNueva::class, 1);
        Event::assertDispatched(ActuacionNueva::class, fn ($e) => $e->actuacionId === $actuacionId);
        Event::assertNotDispatched(InstanciaNueva::class);
        $this->assertNotNull(DB::table('novedades_pendientes')->where('id', $fila->id)->value('despachada_at'));

        $this->assertSame(0, $despachador->despacharPendientes(100));
        Event::assertDispatchedTimes(ActuacionNueva::class, 1);
    }

    public function test_si_la_transaccion_se_deshace_no_queda_novedad(): void
    {
        [$caso, $cpnu] = $this->casoConUnaActuacion();
        Event::fake([ActuacionNueva::class, InstanciaNueva::class]);

        try {
            DB::transaction(function () use ($caso, $cpnu) {
                app(ReconciliadorCaso::class)->recolectar($caso, $cpnu, new PortalFalso);
                throw new RuntimeException('se deshace todo');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, DB::table('novedades_pendientes')->count());
        Event::assertNothingDispatched();
    }

    public function test_despachar_pendientes_respeta_el_limite_y_el_tipo_permitido(): void
    {
        Event::fake([InstanciaNueva::class]);
        foreach ([1, 2, 3] as $id) {
            DespachadorNovedades::encolar(new InstanciaNueva($id));
        }
        DB::table('novedades_pendientes')->insert(['tipo' => 'App\\Models\\User', 'payload' => '{}', 'created_at' => now()]);

        $despachador = app(DespachadorNovedades::class);
        $this->assertSame(2, $despachador->despacharPendientes(2));
        $this->assertSame(1, $despachador->despacharPendientes(10));
        Event::assertDispatchedTimes(InstanciaNueva::class, 3);
        $this->assertStringContainsString('no permitido', DB::table('novedades_pendientes')->where('tipo', 'App\\Models\\User')->value('ultimo_error'));
    }

    public function test_listener_que_falla_deja_intentos_y_error_y_se_reintenta_en_la_siguiente_llamada(): void
    {
        Exceptions::fake();
        $id = DespachadorNovedades::encolar(new InstanciaNueva(7));
        $llamadas = 0;
        $falla = true;
        Event::listen(InstanciaNueva::class, function () use (&$llamadas, &$falla) {
            $llamadas++;
            if ($falla) {
                throw new RuntimeException('caído');
            }
        });
        $despachador = app(DespachadorNovedades::class);

        $this->assertSame(0, $despachador->despacharPendientes(10));
        $fila = DB::table('novedades_pendientes')->find($id);
        $this->assertSame(1, (int) $fila->intentos);
        $this->assertStringContainsString('caído', $fila->ultimo_error);
        $this->assertNull($fila->despachada_at);
        $this->assertNull($fila->reclamada_at);

        $falla = false;
        $this->assertSame(1, $despachador->despacharPendientes(10));
        $this->assertSame(2, $llamadas);
        $this->assertSame(2, (int) DB::table('novedades_pendientes')->where('id', $id)->value('intentos'));
        $this->assertNotNull(DB::table('novedades_pendientes')->where('id', $id)->value('despachada_at'));
    }

    public function test_tras_10_intentos_no_se_reintenta(): void
    {
        Exceptions::fake();
        $id = DespachadorNovedades::encolar(new InstanciaNueva(7));
        $llamadas = 0;
        Event::listen(InstanciaNueva::class, function () use (&$llamadas) {
            $llamadas++;
            throw new RuntimeException('siempre');
        });
        $despachador = app(DespachadorNovedades::class);

        for ($i = 0; $i < 12; $i++) {
            $despachador->despacharPendientes(10);
        }

        $this->assertSame(10, $llamadas);
        $this->assertSame(10, (int) DB::table('novedades_pendientes')->where('id', $id)->value('intentos'));
        $this->assertSame(0, $despachador->despacharIds([$id]));
        $this->assertSame(10, $llamadas);
    }

    public function test_reclamo_abandonado_se_puede_volver_a_reclamar_a_los_10_minutos(): void
    {
        Event::fake([InstanciaNueva::class]);
        $id = DespachadorNovedades::encolar(new InstanciaNueva(7));
        // Un proceso la reclamó y murió antes de marcarla.
        DB::table('novedades_pendientes')->where('id', $id)->update(['reclamada_at' => now()->subMinutes(2), 'intentos' => 1]);
        $despachador = app(DespachadorNovedades::class);

        $this->assertSame(0, $despachador->despacharPendientes(10));
        Event::assertNothingDispatched();

        $this->travel(9)->minutes();
        $this->assertSame(1, $despachador->despacharPendientes(10));
        Event::assertDispatchedTimes(InstanciaNueva::class, 1);
    }

    public function test_agotadas_cuenta_las_que_llegaron_al_maximo_y_se_reporta_una_sola_vez(): void
    {
        Exceptions::fake();
        Log::spy();
        $id = DespachadorNovedades::encolar(new InstanciaNueva(7));
        DespachadorNovedades::encolar(new InstanciaNueva(8));
        DB::table('novedades_pendientes')->where('id', $id)->update(['intentos' => DespachadorNovedades::MAX_INTENTOS - 1]);
        Event::listen(InstanciaNueva::class, function (InstanciaNueva $e) {
            if ($e->instanciaId === 7) {
                throw new RuntimeException('siempre');
            }
        });
        $despachador = app(DespachadorNovedades::class);

        $this->assertSame(0, $despachador->agotadas());
        $despachador->despacharPendientes(10);
        $despachador->despacharPendientes(10);

        $this->assertSame(1, $despachador->agotadas());
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_el_comando_despacha_pendientes(): void
    {
        Event::fake([InstanciaNueva::class]);
        DespachadorNovedades::encolar(new InstanciaNueva(1));

        $this->artisan('procesalia:despachar-novedades')->expectsOutputToContain('1')->assertSuccessful();

        Event::assertDispatchedTimes(InstanciaNueva::class, 1);
    }
}
