<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Fuentes\Cpnu\RitmoCpnu;
use App\Models\Revision;
use App\Models\User;
use App\Notifications\ResumenDiarioRecolector;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\ConfirmacionContinua;
use App\Recoleccion\ResumenDiario;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Nunca en silencio (Plan 2c): un resumen diario por correo a los superadministradores con la
 * verificación de las 09:50, el déficit de capacidad y los trabajos fallidos, dentro del horario de
 * comunicaciones (hábil 07-19; lo de otros días sale en la siguiente ventana). Solo conteos.
 */
class ResumenDiarioTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['fuentes.avisos.activos' => true]);
        $this->super = User::factory()->create();
        $this->super->forceFill(['organizacion_id' => null, 'rol' => Rol::Superadmin])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bogota(string $cuando): Carbon
    {
        return Carbon::parse($cuando, 'America/Bogota')->utc();
    }

    private function enviar(string $bogota): void
    {
        Carbon::setTestNow($this->bogota($bogota));
        $this->artisan('procesalia:resumen-diario')->assertSuccessful();
    }

    private function verificacion(array $cambios = []): void
    {
        Cache::forever(BarridoMatutino::CLAVE_RESULTADO, $cambios + [
            'fecha' => '2026-11-26', 'casos' => 167, 'cubiertos_por_estado' => 150, 'cubiertos_por_radicado' => 10,
            'sin_revisar' => 7, 'a_tiempo' => false, 'ventana_desde' => '08:00', 'ventana_hasta' => '09:50',
            'juzgados' => ['leido' => 20, 'sin_estado' => 5, 'prefijo_sin_resultados' => 1, 'sin_formato' => 2,
                'fallido' => 1, 'sin_consultar' => 0, 'sin_prefijo' => 3],
            'por_juzgado' => [],
        ]);
    }

    /** @return list<string> líneas del correo */
    private function lineas(ResumenDiarioRecolector $n): array
    {
        $m = $n->toMail($this->super);

        return array_merge([$m->subject], $m->introLines);
    }

    public function test_dia_habil_envia_un_resumen_a_los_superadmin_con_que_hacer_y_sin_radicados(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->verificacion();
        Cache::put(ConfirmacionContinua::PREFIJO_DEFICIT.'2026-11-26', 139, now()->addDay());
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'prioritaria',
            'payload' => '{}', 'exception' => 'x', 'failed_at' => $this->bogota('2026-11-26 06:00')]);

        $this->enviar('2026-11-26 10:00');

        Notification::assertSentTo($this->super, ResumenDiarioRecolector::class, function (ResumenDiarioRecolector $n) {
            $todo = implode("\n", $this->lineas($n));

            return str_contains($todo, '160 de 167')
                && str_contains($todo, 'Faltan 7 casos') && str_contains($todo, 'Estado leído: 20')
                && str_contains($todo, 'Sin formato: 2') && str_contains($todo, 'Sin prefijo: 3')
                && str_contains($todo, 'faltan hasta 139 casos por hora') && ! str_contains($todo, 'CONFIRMACION_CADA_DIAS')
                && str_contains($todo, 'Trabajos fallidos desde el resumen anterior: 1')
                && substr_count($todo, 'Qué hacer') >= 5
                && str_contains($n->toMail($this->super)->subject, 'requiere atención');
        });
        Notification::assertNotSentTo($admin, ResumenDiarioRecolector::class);

        $this->enviar('2026-11-26 10:10'); // una sola vez por día
        Notification::assertSentToTimes($this->super, ResumenDiarioRecolector::class, 1);
    }

    public function test_sin_problemas_el_resumen_lo_dice(): void
    {
        $this->verificacion(['cubiertos_por_radicado' => 17, 'sin_revisar' => 0, 'a_tiempo' => true,
            'juzgados' => ['leido' => 20, 'sin_estado' => 5, 'prefijo_sin_resultados' => 0, 'sin_formato' => 0, 'fallido' => 0, 'sin_consultar' => 0, 'sin_prefijo' => 0]]);

        $this->enviar('2026-11-26 10:00');

        Notification::assertSentTo($this->super, ResumenDiarioRecolector::class, function (ResumenDiarioRecolector $n) {
            $todo = implode("\n", $this->lineas($n));

            return str_contains($todo, '167 de 167') && ! str_contains($todo, 'Qué hacer') && ! str_contains($n->toMail($this->super)->subject, 'atención');
        });
    }

    public function test_informa_el_porcentaje_revisado_en_24_h_el_deficit_y_el_ritmo_de_cpnu(): void
    {
        Carbon::setTestNow($this->bogota('2026-11-25 10:00'));
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->verificacion(['cubiertos_por_radicado' => 17, 'sin_revisar' => 0, 'a_tiempo' => true,
            'juzgados' => ['leido' => 20, 'sin_estado' => 5, 'prefijo_sin_resultados' => 0, 'sin_formato' => 0, 'fallido' => 0, 'sin_consultar' => 0, 'sin_prefijo' => 0]]);
        $casos = [];
        foreach (['05001310300120240000100', '05001310300120240000200', '05001310300120240000300', '05001310300120240000400'] as $r) {
            $casos[] = $this->seguir($org, $admin, $r)->caso_id;
        }
        Carbon::setTestNow($this->bogota('2026-11-26 10:00'));
        foreach (array_slice($casos, 0, 3) as $id) {
            Revision::create(['fuente' => 'cpnu', 'caso_id' => $id, 'inicio' => now()->subHours(3), 'resultado' => 'sin_cambios', 'duracion_ms' => 6000, 'modo' => 'ligera']);
        }
        config(['fuentes.cpnu.pausa_ms' => 5000]);
        RitmoCpnu::registrarPeticion(1000);

        $this->enviar('2026-11-26 10:00');

        Notification::assertSentTo($this->super, ResumenDiarioRecolector::class, function (ResumenDiarioRecolector $n) {
            $todo = implode("\n", $this->lineas($n));

            return str_contains($todo, 'Casos revisados en CPNU en las últimas 24 h: 3 de 4 (75 %)')
                && str_contains($todo, 'Faltan 1 casos por revisar')
                && str_contains($todo, 'pausa actual 5000 ms') && str_contains($todo, '12960 casos por día')
                && str_contains($n->toMail($this->super)->subject, 'requiere atención');
        });
    }

    public function test_antes_de_la_verificacion_no_se_envia(): void
    {
        $this->enviar('2026-11-26 09:40');

        Notification::assertNothingSent();
    }

    public function test_con_avisos_apagados_no_se_envia_y_sale_al_encenderlos(): void
    {
        config(['fuentes.avisos.activos' => false]);
        $this->enviar('2026-11-26 10:00');
        Notification::assertNothingSent();

        config(['fuentes.avisos.activos' => true]);
        $this->enviar('2026-11-26 11:00');
        Notification::assertSentToTimes($this->super, ResumenDiarioRecolector::class, 1);
    }

    public function test_fin_de_semana_sale_en_la_siguiente_ventana_habil(): void
    {
        Cache::put(ConfirmacionContinua::PREFIJO_DEFICIT.'2026-11-28', 12, now()->addDays(3));

        Cache::put(ResumenDiario::PREFIJO_ENVIADO.'2026-11-27', 1, now()->addDays(5)); // el del viernes ya salió
        $this->enviar('2026-11-28 10:00'); // sábado: fuera del horario de comunicaciones
        $this->enviar('2026-11-29 12:00'); // domingo
        Notification::assertNothingSent();

        $this->enviar('2026-11-30 07:00'); // lunes: salen el del sábado y el del domingo
        $dias = [];
        Notification::assertSentTo($this->super, ResumenDiarioRecolector::class, function (ResumenDiarioRecolector $n) use (&$dias) {
            $dias[] = $n->dia;

            return true;
        });
        sort($dias);
        $this->assertSame(['2026-11-28', '2026-11-29'], $dias);
        Notification::assertSentTo($this->super, ResumenDiarioRecolector::class, fn (ResumenDiarioRecolector $n) => $n->dia !== '2026-11-28'
            || str_contains(implode("\n", $this->lineas($n)), 'Día no hábil'));

        $this->enviar('2026-11-30 10:00'); // y el del lunes, tras su verificación
        Notification::assertSentToTimes($this->super, ResumenDiarioRecolector::class, 3);
    }

    public function test_se_programa_y_depende_del_interruptor_de_avisos(): void
    {
        $evento = collect($this->app->make(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'procesalia:resumen-diario'));
        $this->assertNotNull($evento);
        $this->assertTrue($evento->withoutOverlapping);
    }

    public function test_los_fallidos_se_cuentan_desde_el_resumen_anterior(): void
    {
        $fallido = fn (string $bogota) => DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database',
            'queue' => 'recoleccion', 'payload' => '{}', 'exception' => 'x', 'failed_at' => $this->bogota($bogota)]);
        $this->enviar('2026-11-27 10:00'); // viernes: resumen enviado
        $fallido('2026-11-27 12:00');
        $fallido('2026-11-28 03:00'); // sábado de madrugada: más de 24 h antes del lunes

        $this->enviar('2026-11-30 10:00'); // lunes: salen sábado, domingo y lunes

        $total = 0;
        Notification::assertSentTo($this->super, ResumenDiarioRecolector::class, function (ResumenDiarioRecolector $n) use (&$total) {
            if ($n->dia !== '2026-11-27') {
                $total += (int) $n->datos['fallidos'];
            }

            return true;
        });
        $this->assertSame(2, $total);
    }

    public function test_si_el_envio_falla_el_dia_no_queda_marcado(): void
    {
        $original = Notification::getFacadeRoot();
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('cola caída'));
        Carbon::setTestNow($this->bogota('2026-11-26 10:00'));
        try {
            app(ResumenDiario::class)->enviarPendientes();
            $this->fail('Debió propagar la falla');
        } catch (\RuntimeException) {
        }
        Notification::swap($original);

        $this->enviar('2026-11-26 10:05');
        Notification::assertSentToTimes($this->super, ResumenDiarioRecolector::class, 1);
    }
}
