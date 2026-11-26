<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\IncidenteFuente;
use App\Notifications\FuenteCaida;
use App\Notifications\FuenteRestablecida;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Interruptores de activación (RECOLECCION_ACTIVA, FUENTES_AVISOS_ACTIVOS): nada arranca solo
 * al desplegar. Datos sintéticos.
 */
class InterruptoresActivacionTest extends TestCase
{
    use SimulaMonitor;

    public function test_los_interruptores_estan_en_env_example_apagados(): void
    {
        $ejemplo = (string) file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^RECOLECCION_ACTIVA=false$/m', $ejemplo);
        $this->assertMatchesRegularExpression('/^FUENTES_AVISOS_ACTIVOS=false$/m', $ejemplo);
    }

    public function test_la_recoleccion_programada_solo_corre_con_el_interruptor(): void
    {
        $eventos = collect($this->app->make(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'procesalia:corrida-estados')
            || str_contains((string) $e->command, 'procesalia:confirmar-casos') || str_contains((string) $e->command, 'procesalia:verificar-barrido'));
        $this->assertCount(4, $eventos);
        $confirmar = $eventos->first(fn ($e) => str_contains((string) $e->command, 'procesalia:confirmar-casos'));

        config(['fuentes.recoleccion.activa' => false]);
        foreach ($eventos as $e) {
            $this->assertFalse($e->filtersPass($this->app));
        }

        config(['fuentes.recoleccion.activa' => true]);
        $this->travelTo(Carbon::parse('2026-11-26 10:30', 'America/Bogota')); // dentro de su franja
        $this->assertTrue($confirmar->filtersPass($this->app));
    }

    public function test_recolectar_manual_funciona_con_el_interruptor_apagado(): void
    {
        config(['fuentes.recoleccion.activa' => false]);
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), '05001310300120240000100');
        $this->app->instance(ClienteCpnu::class, new CpnuFalso);
        $this->app->instance(ClientePortal::class, new PortalFalso);

        $this->artisan('procesalia:recolectar', ['radicado' => '05001310300120240000100'])
            ->expectsOutputToContain('Caso 050013103001202400001')
            ->assertSuccessful();
    }

    public function test_con_avisos_apagados_el_monitor_abre_y_cierra_incidentes_sin_correo(): void
    {
        config(['fuentes.avisos.activos' => false]);
        $this->usuarioPlataforma();

        $this->fallos('2026-11-25 10:00', 5);
        $inc = IncidenteFuente::sole();
        $this->assertNull($inc->fin_at);
        $this->assertNull($inc->aviso_caida_at);

        $this->exitos('2026-11-25 10:30', 2);
        $inc->refresh();
        $this->assertNotNull($inc->fin_at);
        $this->assertNull($inc->aviso_caida_at);
        $this->assertNull($inc->aviso_restablecimiento_at);
        $this->assertSame(0, (int) $inc->usuarios_avisados);
        Notification::assertNothingSent();
    }

    public function test_al_encender_los_avisos_un_incidente_abierto_sigue_las_reglas_normales(): void
    {
        config(['fuentes.avisos.activos' => false]);
        $u = $this->usuarioPlataforma();
        $this->fallos('2026-11-25 10:00', 6);
        Notification::assertNothingSent();

        config(['fuentes.avisos.activos' => true]);
        // Fuera de horario (sábado) aún espera, como cualquier aviso diferido.
        $this->soloAvisos('2026-11-28 10:00');
        Notification::assertNothingSent();

        $this->soloAvisos('2026-11-30 07:00');
        Notification::assertSentTo($u, FuenteCaida::class);
        $this->assertNotNull(IncidenteFuente::sole()->aviso_caida_at);

        $this->exitos('2026-11-30 08:00', 2);
        Notification::assertSentTo($u, FuenteRestablecida::class);
    }

    public function test_un_incidente_cerrado_con_avisos_apagados_nunca_avisa_despues(): void
    {
        config(['fuentes.avisos.activos' => false]);
        $u = $this->usuarioPlataforma();
        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 10:30', 2);

        config(['fuentes.avisos.activos' => true]);
        $this->soloAvisos('2026-11-25 11:00');
        $this->soloAvisos('2026-11-26 09:00');

        Notification::assertNotSentTo($u, FuenteCaida::class);
        Notification::assertNotSentTo($u, FuenteRestablecida::class);
    }

    public function test_con_recoleccion_apagada_cerrar_un_incidente_no_encola_la_recoleccion_completa(): void
    {
        config(['fuentes.recoleccion.activa' => false]);
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), '05001310300120240000100');

        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 10:30', 2);

        $this->assertNotNull(IncidenteFuente::sole()->fin_at);
        Queue::assertNotPushed(RecolectarLote::class);
    }
}
