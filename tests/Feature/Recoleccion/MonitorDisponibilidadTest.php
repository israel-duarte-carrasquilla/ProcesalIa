<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Models\User;
use App\Notifications\FuenteCaida;
use App\Notifications\FuenteRestablecida;
use App\Recoleccion\MonitorDisponibilidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Fechas (Bogotá): 2026-11-25 miércoles hábil; 2026-11-28 sábado.
 */
class MonitorDisponibilidadTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake([RecolectarLote::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function monitor(): MonitorDisponibilidad
    {
        return app(MonitorDisponibilidad::class);
    }

    /** Una pasada del comando: sonda (null = éxito) y avisos pendientes. */
    private function minuto(string $bogota, ?string $error, string $fuente = 'cpnu'): void
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
        $this->monitor()->registrar($fuente, $error);
        $this->monitor()->procesarAvisos();
    }

    /** Solo revisa avisos (sin sonda nueva). */
    private function soloAvisos(string $bogota): void
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
        $this->monitor()->procesarAvisos();
    }

    /** $n fallos, uno por minuto desde $desde (Bogotá). */
    private function fallos(string $desde, int $n, string $fuente = 'cpnu'): void
    {
        $t = Carbon::parse($desde, 'America/Bogota');
        for ($i = 0; $i < $n; $i++) {
            $this->minuto($t->copy()->addMinutes($i)->format('Y-m-d H:i:s'), 'red: sin conexión', $fuente);
        }
    }

    private function exitos(string $desde, int $n, string $fuente = 'cpnu'): void
    {
        $t = Carbon::parse($desde, 'America/Bogota');
        for ($i = 0; $i < $n; $i++) {
            $this->minuto($t->copy()->addMinutes($i)->format('Y-m-d H:i:s'), null, $fuente);
        }
    }

    private function usuarioPlataforma(Rol $rol = Rol::Superadmin): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => $rol])->save();

        return $u->refresh();
    }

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

    // ------------------------------------------------------------------ avisos

    public function test_caida_en_dia_habil_a_las_10_avisa_de_inmediato_a_todos_los_activos(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $finanzas = $this->usuarioDe($org, Rol::Finanzas);
        $desactivado = $this->usuarioDe($org, Rol::Abogado);
        $desactivado->forceFill(['desactivado_at' => now()])->save();
        $superadmin = $this->usuarioPlataforma();
        $finPlataforma = $this->usuarioPlataforma(Rol::FinanzasPlataforma);
        $suspendida = $this->organizacionActiva('Suspendida');
        $suspendida->forceFill(['estado' => EstadoOrganizacion::Suspendida])->save();
        $deSuspendida = $this->usuarioDe($suspendida, Rol::AdminOrganizacion);
        $pendiente = $this->organizacionActiva('Pendiente');
        $pendiente->forceFill(['estado' => EstadoOrganizacion::PendienteAprobacion])->save();
        $dePendiente = $this->usuarioDe($pendiente, Rol::AdminOrganizacion);

        $this->fallos('2026-11-25 09:56', 5);

        Notification::assertSentTo([$abogado, $finanzas, $superadmin, $finPlataforma], FuenteCaida::class);
        Notification::assertNotSentTo([$desactivado, $deSuspendida, $dePendiente], FuenteCaida::class);
        $inc = IncidenteFuente::sole();
        $this->assertSame('2026-11-25 15:00:00', $inc->aviso_caida_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(4, $inc->usuarios_avisados);
    }

    public function test_el_aviso_de_caida_sale_una_sola_vez(): void
    {
        $this->usuarioPlataforma();
        $this->fallos('2026-11-25 10:00', 15);

        Notification::assertSentTimes(FuenteCaida::class, 1);
    }

    public function test_caida_en_sabado_no_envia_correo(): void
    {
        $this->usuarioPlataforma();

        $this->fallos('2026-11-28 10:00', 5);
        $this->soloAvisos('2026-11-28 15:00');

        $this->assertSame(1, IncidenteFuente::count());
        Notification::assertNothingSent();
    }

    public function test_caida_a_las_5_que_sigue_a_las_7_de_un_dia_habil_avisa_a_las_7(): void
    {
        $u = $this->usuarioPlataforma();

        $this->fallos('2026-11-25 05:00', 5);
        $this->soloAvisos('2026-11-25 06:59:59');
        Notification::assertNothingSent();

        $this->fallos('2026-11-25 07:00', 1);

        Notification::assertSentTo($u, FuenteCaida::class);
        $this->assertSame('2026-11-25 12:00:00', IncidenteFuente::sole()->aviso_caida_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_caida_de_20_a_23_no_envia_correos_y_queda_en_el_historial(): void
    {
        $this->usuarioPlataforma();

        $this->fallos('2026-11-25 20:00', 5);
        $this->exitos('2026-11-25 23:00', 2);
        $this->soloAvisos('2026-11-26 07:00');

        Notification::assertNothingSent();
        $inc = IncidenteFuente::sole();
        $this->assertFalse($inc->estaAbierto());
        $this->assertSame(3 * 3600, $inc->duracion_segundos);
        $this->assertNull($inc->aviso_caida_at);
        $this->assertNull($inc->aviso_restablecimiento_at);
    }

    public function test_restablecimiento_sin_aviso_de_caida_previo_no_envia_correo(): void
    {
        $this->usuarioPlataforma();

        // Abre el sábado y cierra el lunes 06:00 (antes de la ventana): nunca se avisó la caída.
        $this->fallos('2026-11-28 10:00', 5);
        $this->exitos('2026-11-30 06:00', 2);
        $this->soloAvisos('2026-11-30 10:00');

        Notification::assertNothingSent();
    }

    public function test_restablecimiento_en_horario_tras_aviso_de_caida_avisa_con_duracion(): void
    {
        $u = $this->usuarioPlataforma();

        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 11:30', 2);

        Notification::assertSentTo($u, FuenteRestablecida::class, function (FuenteRestablecida $n) {
            return $n->duracionSegundos === 5400;
        });
        $this->assertNotNull(IncidenteFuente::sole()->aviso_restablecimiento_at);
        Notification::assertSentTimes(FuenteRestablecida::class, 1);
    }

    public function test_restablecimiento_fuera_de_horario_tras_aviso_sale_al_abrir_la_ventana(): void
    {
        $u = $this->usuarioPlataforma();

        $this->fallos('2026-11-25 18:00', 5);
        Notification::assertSentTo($u, FuenteCaida::class);

        $this->exitos('2026-11-25 20:00', 2);
        $this->soloAvisos('2026-11-26 06:59');
        Notification::assertNotSentTo($u, FuenteRestablecida::class);

        $this->soloAvisos('2026-11-26 07:00');
        Notification::assertSentTo($u, FuenteRestablecida::class);
        $this->assertSame('2026-11-26 12:00:00', IncidenteFuente::sole()->aviso_restablecimiento_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_avisos_en_tandas_con_retraso_de_un_minuto_por_tanda(): void
    {
        config(['fuentes.avisos.por_minuto' => 2]);
        $usuarios = collect(range(1, 5))->map(fn () => $this->usuarioPlataforma());

        $this->fallos('2026-11-25 10:00', 5);

        $base = Carbon::parse('2026-11-25 10:04', 'America/Bogota');
        foreach ($usuarios as $i => $u) {
            $tanda = intdiv($i, 2);
            Notification::assertSentTo($u, FuenteCaida::class, function (FuenteCaida $n) use ($base, $tanda) {
                return $n->delay instanceof \DateTimeInterface
                    && Carbon::instance($n->delay)->equalTo($base->copy()->addMinutes($tanda));
            });
        }
        $this->assertSame(5, IncidenteFuente::sole()->usuarios_avisados);
    }

    public function test_contenido_del_aviso_de_caida(): void
    {
        $u = $this->usuarioPlataforma();
        $this->fallos('2026-11-25 10:42', 5);

        $correo = null;
        Notification::assertSentTo($u, FuenteCaida::class, function (FuenteCaida $n) use ($u, &$correo) {
            $correo = $n->toMail($u);

            return true;
        });
        $texto = implode("\n", [$correo->subject, ...$correo->introLines, ...$correo->outroLines]);
        $this->assertStringContainsString('Consulta de Procesos', $texto);
        $this->assertStringContainsString('10:42', $texto);
        $this->assertStringContainsString('Rama Judicial', $texto);
        $this->assertStringContainsString('automáticamente', $texto);
        $this->assertSame(['mail'], (new FuenteCaida('cpnu', now()))->via($u));
    }

    public function test_contenido_del_aviso_de_restablecimiento(): void
    {
        $u = $this->usuarioPlataforma();
        $this->fallos('2026-11-25 10:00', 5, 'portal');
        $this->exitos('2026-11-25 11:25', 2, 'portal');

        $correo = null;
        Notification::assertSentTo($u, FuenteRestablecida::class, function (FuenteRestablecida $n) use ($u, &$correo) {
            $correo = $n->toMail($u);

            return true;
        });
        $texto = implode("\n", [$correo->subject, ...$correo->introLines, ...$correo->outroLines]);
        $this->assertStringContainsString('Publicaciones Procesales', $texto);
        $this->assertStringContainsString('10:00', $texto);
        $this->assertStringContainsString('1 h 25 min', $texto);
    }

    // ------------------------------------------------------------------ recolección al cerrar

    public function test_al_cerrar_el_incidente_se_encola_recoleccion_completa_de_esa_fuente(): void
    {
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
