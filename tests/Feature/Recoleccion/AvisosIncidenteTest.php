<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\IncidenteFuente;
use App\Models\User;
use App\Notifications\FuenteCaida;
use App\Notifications\FuenteRestablecida;
use App\Recoleccion\AvisosIncidente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Avisos de caída y restablecimiento: horario, destinatarios, tandas, orden y contenido. */
class AvisosIncidenteTest extends TestCase
{
    use SimulaMonitor;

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
        $rechazada = $this->organizacionActiva('Rechazada');
        $rechazada->forceFill(['estado' => EstadoOrganizacion::Rechazada])->save();
        $deRechazada = $this->usuarioDe($rechazada, Rol::AdminOrganizacion);
        $invitado = $this->usuarioDe($org, Rol::Abogado);
        $invitado->forceFill(['invitacion_aceptada_at' => null])->save();

        $this->fallos('2026-11-25 09:56', 5);

        Notification::assertSentTo([$abogado, $finanzas, $superadmin, $finPlataforma], FuenteCaida::class);
        Notification::assertNotSentTo([$desactivado, $deSuspendida, $dePendiente, $deRechazada, $invitado], FuenteCaida::class);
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
        $inc = IncidenteFuente::sole();
        $this->assertNotNull($inc->aviso_restablecimiento_at);
        $this->assertSame(1, $inc->usuarios_avisados);
        $this->assertSame(1, $inc->usuarios_avisados_restablecimiento);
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
        $this->assertStringContainsString('La Consulta de Procesos de la Rama Judicial no responde', $texto);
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
        $this->assertStringContainsString('Las Publicaciones Procesales de la Rama Judicial volvieron a responder', $texto);
        $this->assertStringContainsString('10:00', $texto);
        $this->assertStringContainsString('1 h 25 min', $texto);
    }

    public function test_aviso_de_caida_de_las_publicaciones_concuerda_en_plural(): void
    {
        $u = $this->usuarioPlataforma();
        $this->fallos('2026-11-25 10:00', 5, 'portal');

        Notification::assertSentTo($u, FuenteCaida::class, function (FuenteCaida $n) use ($u) {
            $correo = $n->toMail($u);
            $texto = implode("\n", [$correo->subject, ...$correo->introLines]);

            return str_contains($texto, 'Las Publicaciones Procesales de la Rama Judicial no responden');
        });
    }

    // ------------------------------------------------------------------ orden, tandas y exactamente una vez

    public function test_las_tandas_de_distintos_avisos_no_se_solapan(): void
    {
        config(['fuentes.avisos.por_minuto' => 2]);
        $usuarios = collect(range(1, 3))->map(fn () => $this->usuarioPlataforma());
        $minuto = fn ($n) => (int) round(Carbon::parse('2026-11-25 10:04', 'America/Bogota')->diffInMinutes(Carbon::instance($n->delay), true));

        // Ambas fuentes caen a la vez: cpnu ocupa los minutos 0 y 1; el portal, 2 y 3.
        $this->fallos('2026-11-25 10:00', 5, 'cpnu');
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:04', 'America/Bogota')->utc());
        for ($i = 0; $i < 5; $i++) {
            $this->monitor()->registrar('portal', 'red: x');
        }
        $this->monitor()->procesarAvisos();
        // cpnu se restablece enseguida: su aviso va después de todas las tandas anteriores.
        $this->exitos('2026-11-25 10:05', 2, 'cpnu');

        $minutos = ['caida-cpnu' => [], 'caida-portal' => [], 'rest-cpnu' => []];
        foreach ($usuarios as $u) {
            Notification::assertSentTo($u, FuenteCaida::class, function (FuenteCaida $n) use (&$minutos, $minuto) {
                $minutos['caida-'.$n->fuente][] = $minuto($n);

                return true;
            });
            Notification::assertSentTo($u, FuenteRestablecida::class, function (FuenteRestablecida $n) use (&$minutos, $minuto) {
                $minutos['rest-'.$n->fuente][] = $minuto($n);

                return true;
            });
        }
        $this->assertSame([0, 0, 1], $minutos['caida-cpnu']);
        $this->assertSame([2, 2, 3], $minutos['caida-portal']);
        $this->assertSame([4, 4, 5], $minutos['rest-cpnu']);
    }

    public function test_a_las_7_salen_primero_los_restablecimientos_pendientes(): void
    {
        $this->usuarioPlataforma();
        // cpnu: avisada la caída a las 18:00, restablecida a las 20:00 (pendiente).
        $this->fallos('2026-11-25 18:00', 5, 'cpnu');
        $this->exitos('2026-11-25 20:00', 2, 'cpnu');
        // portal: cae de noche y sigue caído a las 07:00.
        $this->fallos('2026-11-26 05:00', 5, 'portal');

        $orden = [];
        Notification::fake();
        $this->soloAvisos('2026-11-26 07:00');
        Notification::assertSentTo(User::first(), FuenteRestablecida::class, function ($n) use (&$orden) {
            $orden['rest'] = $n->delay;

            return true;
        });
        Notification::assertSentTo(User::first(), FuenteCaida::class, function ($n) use (&$orden) {
            $orden['caida'] = $n->delay;

            return true;
        });
        $this->assertTrue(Carbon::instance($orden['rest'])->lessThan(Carbon::instance($orden['caida'])));
    }

    public function test_restablecimiento_pendiente_se_omite_si_la_fuente_volvio_a_caer(): void
    {
        $this->usuarioPlataforma();
        $this->fallos('2026-11-25 18:00', 5);
        $this->exitos('2026-11-25 20:00', 2);
        $this->fallos('2026-11-26 05:00', 5);
        Notification::fake();

        $this->soloAvisos('2026-11-26 07:00');

        Notification::assertNotSentTo(User::first(), FuenteRestablecida::class);
        Notification::assertSentTo(User::first(), FuenteCaida::class);
        $viejo = IncidenteFuente::orderBy('id')->first();
        $this->assertTrue($viejo->restablecimiento_omitido);
        $this->assertNull($viejo->aviso_restablecimiento_at);
    }

    public function test_marcar_y_encolar_el_aviso_es_atomico(): void
    {
        $this->usuarioPlataforma();
        $this->app->bind(AvisosIncidente::class, fn () => new class extends AvisosIncidente
        {
            public function destinatarios(): Builder
            {
                throw new RuntimeException('falla al encolar');
            }
        });

        try {
            $this->fallos('2026-11-25 10:00', 5);
            $this->fail('Se esperaba la excepción');
        } catch (RuntimeException $e) {
            $this->assertSame('falla al encolar', $e->getMessage());
        }

        $this->assertNull(IncidenteFuente::sole()->aviso_caida_at);
    }

    public function test_la_recoleccion_completa_al_cerrar_no_se_repite_en_30_minutos(): void
    {
        // El seguimiento se crea en la fecha simulada (ver MonitorDisponibilidadTest).
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00', 'America/Bogota')->utc());
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), '05001310300120240000100');

        $this->fallos('2026-11-25 10:00', 5);
        $this->exitos('2026-11-25 10:10', 2);
        $this->fallos('2026-11-25 10:12', 5);
        $this->exitos('2026-11-25 10:20', 2);
        Queue::assertPushed(RecolectarLote::class, 1);

        Cache::forget('recoleccion-completa:cpnu');
        $this->fallos('2026-11-25 10:45', 5);
        $this->exitos('2026-11-25 10:55', 2);
        Queue::assertPushed(RecolectarLote::class, 2);
    }
}
