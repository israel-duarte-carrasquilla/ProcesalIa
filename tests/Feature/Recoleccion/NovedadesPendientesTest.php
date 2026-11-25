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
        $this->assertSame(['actuacionId' => $actuacionId, 'esFijacionEstado' => false], json_decode($fila->payload, true));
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
}
