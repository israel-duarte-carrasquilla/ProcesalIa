<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Incidentes: apertura, cierre, rachas y recolección al cerrar. */
class MonitorDisponibilidadTest extends TestCase
{
    use SimulaMonitor;

    // ------------------------------------------------------------------ incidentes

    public function test_cuatro_fallos_no_abren_incidente_el_quinto_si_con_inicio_en_el_primero(): void
    {
        $this->fallos('2026-11-25 10:00', 4);
        $this->assertSame(0, IncidenteFuente::count());
        $this->assertSame(4, EstadoFuente::where('fuente', 'cpnu')->value('fallos_consecutivos'));

        $this->fallos('2026-11-25 10:04', 1);

        $inc = IncidenteFuente::sole();
        $this->assertSame('cpnu', $inc->fuente);
        $this->assertTrue($inc->estaAbierto());
        $this->assertSame('2026-11-25 15:00:00', $inc->inicio_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('red: sin conexión', $inc->ultimo_error);
        $this->assertSame($inc->id, EstadoFuente::where('fuente', 'cpnu')->value('incidente_abierto_id'));
    }

    public function test_un_exito_reinicia_la_racha_de_fallos(): void
    {
        $this->fallos('2026-11-25 10:00', 4);
        $this->exitos('2026-11-25 10:04', 1);
        $this->fallos('2026-11-25 10:05', 4);

        $this->assertSame(0, IncidenteFuente::count());
    }

    public function test_las_fuentes_se_cuentan_por_separado(): void
    {
        $this->fallos('2026-11-25 10:00', 5, 'portal');
        $this->fallos('2026-11-25 10:00', 4, 'cpnu');

        $this->assertSame(['portal'], IncidenteFuente::pluck('fuente')->all());
    }

    public function test_dos_exitos_cierran_con_duracion_correcta(): void
    {
        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 10:30', 1);
        $this->assertTrue(IncidenteFuente::sole()->estaAbierto());

        $this->exitos('2026-11-25 10:31', 1);

        $inc = IncidenteFuente::sole();
        $this->assertFalse($inc->estaAbierto());
        // Fin = primer éxito de la racha (10:30); inicio = primer fallo (10:00).
        $this->assertSame('2026-11-25 15:30:00', $inc->fin_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1800, $inc->duracion_segundos);
        $this->assertNull(EstadoFuente::where('fuente', 'cpnu')->value('incidente_abierto_id'));
    }

    public function test_un_fallo_entre_exitos_no_cierra(): void
    {
        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 10:30', 1);
        $this->fallos('2026-11-25 10:31', 1);
        $this->exitos('2026-11-25 10:32', 1);

        $this->assertTrue(IncidenteFuente::sole()->estaAbierto());
        $this->exitos('2026-11-25 10:33', 1);
        $this->assertSame(32 * 60, IncidenteFuente::sole()->duracion_segundos);
    }

    public function test_seguir_fallando_no_abre_otro_incidente(): void
    {
        $this->fallos('2026-11-25 10:00', 12);

        $this->assertSame(1, IncidenteFuente::count());
    }

    // ------------------------------------------------------------------ rachas viejas y estado HTTP

    public function test_una_racha_de_fallos_vieja_se_reinicia_y_no_es_inicio_de_incidente(): void
    {
        $this->fallos('2026-11-25 10:00', 4);
        // Más de 3 minutos sin verificar (p. ej. el cron se detuvo).
        $this->fallos('2026-11-25 10:10', 4);
        $this->assertSame(0, IncidenteFuente::count());

        $this->fallos('2026-11-25 10:14', 1);

        $this->assertSame('2026-11-25 15:10:00', IncidenteFuente::sole()->inicio_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_una_racha_de_exitos_vieja_se_reinicia(): void
    {
        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 10:30', 1);
        $this->exitos('2026-11-25 10:40', 1);
        $this->assertTrue(IncidenteFuente::sole()->estaAbierto());

        $this->exitos('2026-11-25 10:41', 1);
        $this->assertSame('2026-11-25 15:40:00', IncidenteFuente::sole()->fin_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_el_incidente_guarda_el_ultimo_estado_http(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00', 'America/Bogota')->utc());
        for ($i = 0; $i < 5; $i++) {
            Carbon::setTestNow(now()->addMinute());
            $this->monitor()->registrar('cpnu', 'http: CPNU respondió HTTP 429', 429);
        }
        $this->assertSame(429, IncidenteFuente::sole()->ultimo_http_status);

        Carbon::setTestNow(now()->addMinute());
        $this->monitor()->registrar('cpnu', 'red: timeout', null);
        $this->assertNull(IncidenteFuente::sole()->ultimo_http_status);
    }

    public function test_errores_internos_consecutivos_se_cuentan_y_avisan_una_vez_sin_abrir_incidente(): void
    {
        Log::spy();
        for ($i = 0; $i < 12; $i++) {
            $this->monitor()->registrarErrorInterno('portal', new RuntimeException('bug'));
        }

        $this->assertSame(12, EstadoFuente::where('fuente', 'portal')->value('errores_internos_consecutivos'));
        Log::shouldHaveReceived('critical')->once();
        $this->assertSame(0, IncidenteFuente::count());

        $this->monitor()->registrar('portal', null);
        $this->assertSame(0, EstadoFuente::where('fuente', 'portal')->value('errores_internos_consecutivos'));
    }

    // ------------------------------------------------------------------ recolección al cerrar

    public function test_al_cerrar_el_incidente_se_encola_recoleccion_completa_de_esa_fuente(): void
    {
        // El seguimiento se crea en la fecha simulada: si se crea con el reloj real, después del
        // 25-nov el caso aún no estaría activo en el escenario y no habría lotes que encolar.
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00', 'America/Bogota')->utc());
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->seguir($org, $admin, '05001310300120240000100');
        $this->seguir($org, $admin, '05001310300120240000200');

        $this->fallos('2026-11-25 10:00', 5);
        Queue::assertNothingPushed();

        $this->exitos('2026-11-25 10:30', 2);

        Queue::assertPushed(RecolectarLote::class, function (RecolectarLote $j) {
            return $j->fuentes === ['cpnu'] && count($j->casoIds) === 2;
        });
    }
}
