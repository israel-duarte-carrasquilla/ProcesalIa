<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\Revision;
use App\Recoleccion\BarridoMatutino;
use Illuminate\Console\Scheduling\Event as EventoProgramado;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Requisito del dueño: todos los casos se consultan entre las 08:00 y las 09:00 (Bogotá). Datos sintéticos. */
class BarridoMatutinoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R1 = '05001310300120240000100';

    private const R2 = '05001310300120240000200';

    private const R3 = '05001310300120240000300';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bogota(string $cuando): Carbon
    {
        return Carbon::parse($cuando, 'America/Bogota')->utc();
    }

    private function caso(string $radicado): Caso
    {
        $org = $this->organizacionActiva('Org '.$radicado);
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), $radicado);

        return Caso::where('radicado_base', substr($radicado, 0, 21))->firstOrFail();
    }

    private function revision(Caso $caso, string $fuente, Carbon $inicio, string $resultado = 'ok'): void
    {
        Revision::create(['fuente' => $fuente, 'caso_id' => $caso->id, 'inicio' => $inicio, 'resultado' => $resultado,
            'error_tipo' => $resultado === 'error' ? 'http' : null]);
    }

    private function programado(string $comando): EventoProgramado
    {
        foreach ($this->app->make(Schedule::class)->events() as $e) {
            if (str_contains((string) $e->command, $comando)) {
                return $e;
            }
        }
        $this->fail("No está programado {$comando}");
    }

    private function corre(string $comando): bool
    {
        $e = $this->programado($comando);

        return $e->isDue($this->app) && $e->filtersPass($this->app);
    }

    // ------------------------------------------------------------------ programación

    public function test_el_barrido_se_programa_a_las_8_de_bogota_todos_los_dias(): void
    {
        $e = $this->programado('procesalia:barrido-matutino');
        $this->assertSame('America/Bogota', $e->timezone);
        $this->assertSame('0 8 * * *', $e->expression);

        Carbon::setTestNow($this->bogota('2026-11-28 08:00')); // sábado
        $this->assertTrue($this->corre('procesalia:barrido-matutino'));
        Carbon::setTestNow($this->bogota('2026-11-26 07:00'));
        $this->assertFalse($this->corre('procesalia:barrido-matutino'));
        // 08:00 UTC no es 08:00 en Bogotá.
        Carbon::setTestNow(Carbon::parse('2026-11-26 08:00', 'UTC'));
        $this->assertFalse($this->corre('procesalia:barrido-matutino'));
    }

    public function test_el_barrido_solo_corre_con_la_recoleccion_activa(): void
    {
        config(['fuentes.recoleccion.activa' => false]);
        Carbon::setTestNow($this->bogota('2026-11-26 08:00'));

        $this->assertFalse($this->corre('procesalia:barrido-matutino'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido'));
    }

    public function test_la_corrida_de_cada_hora_no_corre_a_las_8_de_bogota(): void
    {
        Carbon::setTestNow($this->bogota('2026-11-26 08:00'));
        $this->assertFalse($this->corre('procesalia:recolectar'));

        Carbon::setTestNow($this->bogota('2026-11-26 07:00'));
        $this->assertTrue($this->corre('procesalia:recolectar'));
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));
        $this->assertTrue($this->corre('procesalia:recolectar'));
    }

    public function test_la_verificacion_se_programa_a_las_9_de_bogota(): void
    {
        $e = $this->programado('procesalia:verificar-barrido');
        $this->assertSame('America/Bogota', $e->timezone);

        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));
        $this->assertTrue($this->corre('procesalia:verificar-barrido'));
        Carbon::setTestNow($this->bogota('2026-11-26 08:00'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido'));
    }

    // ------------------------------------------------------------------ despacho

    public function test_el_barrido_encola_todos_los_casos_empezando_por_los_menos_recientes(): void
    {
        Queue::fake();
        config(['fuentes.recoleccion.lote' => 1]);
        Carbon::setTestNow($this->bogota('2026-11-26 08:00'));
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        $this->revision($a, 'cpnu', $this->bogota('2026-11-25 19:00'));
        $this->revision($a, 'portal', $this->bogota('2026-11-25 19:00'));
        // C: el portal es reciente, pero CPNU solo lo consultó bien hace dos días.
        $this->revision($c, 'cpnu', $this->bogota('2026-11-24 10:00'));
        $this->revision($c, 'cpnu', $this->bogota('2026-11-25 20:00'), 'error');
        $this->revision($c, 'portal', $this->bogota('2026-11-25 20:00'));
        // B nunca se consultó: va primero.

        $this->artisan('procesalia:barrido-matutino')->assertSuccessful();

        $orden = Queue::pushed(RecolectarLote::class)->map(fn (RecolectarLote $j) => $j->casoIds)->values()->all();
        $this->assertSame([[$b->id], [$c->id], [$a->id]], $orden);
        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['cpnu', 'portal'] && $j->queue === 'recoleccion');

        $despacho = Cache::get(BarridoMatutino::CLAVE_DESPACHO);
        $this->assertSame('2026-11-26', $despacho['fecha']);
        $this->assertSame(3, $despacho['casos']);
        $this->assertSame(3, $despacho['lotes']);
    }

    public function test_el_barrido_no_se_omite_por_lotes_pendientes(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        Carbon::setTestNow($this->bogota('2026-11-26 08:00'));
        $this->caso(self::R1);
        DB::table('jobs')->insert(['queue' => 'recoleccion', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);

        $this->artisan('procesalia:barrido-matutino')->assertSuccessful();

        Queue::assertPushed(RecolectarLote::class, 1);
    }

    // ------------------------------------------------------------------ verificación de las 09:00

    public function test_verificacion_con_el_barrido_completo(): void
    {
        Log::spy();
        Carbon::setTestNow($this->bogota('2026-11-26 07:00')); // seguidos antes del barrido
        foreach ([self::R1, self::R2] as $r) {
            $caso = $this->caso($r);
            $this->revision($caso, 'cpnu', $this->bogota('2026-11-26 08:05'));
            $this->revision($caso, 'portal', $this->bogota('2026-11-26 08:06'), 'sin_cambios');
        }
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));

        $this->artisan('procesalia:verificar-barrido')->assertSuccessful();

        Log::shouldNotHaveReceived('critical');
        $res = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        $this->assertSame('2026-11-26', $res['fecha']);
        $this->assertSame(2, $res['casos']);
        $this->assertSame(['cpnu' => 2, 'portal' => 2], $res['consultados']);
        $this->assertSame(['cpnu' => 0, 'portal' => 0], $res['faltan']);
        $this->assertTrue($res['a_tiempo']);
        $this->assertFalse($res['excede_capacidad']);
    }

    public function test_verificacion_con_el_barrido_incompleto_deja_un_critical_solo_con_conteos(): void
    {
        Log::spy();
        Carbon::setTestNow($this->bogota('2026-11-26 07:00')); // seguidos antes del barrido
        $a = $this->caso(self::R1);
        $b = $this->caso(self::R2);
        $c = $this->caso(self::R3);
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));
        foreach ([$a, $b, $c] as $caso) {
            $this->revision($caso, 'portal', $this->bogota('2026-11-26 08:10'));
        }
        $this->revision($a, 'cpnu', $this->bogota('2026-11-26 08:10'));
        $this->revision($b, 'cpnu', $this->bogota('2026-11-26 08:12'), 'error'); // falla: no cuenta
        $this->revision($c, 'cpnu', $this->bogota('2026-11-26 07:59')); // antes de las 08:00: no cuenta

        $this->artisan('procesalia:verificar-barrido')->assertSuccessful();

        Log::shouldHaveReceived('critical')->once()->withArgs(function ($msg, $ctx = []) {
            $todo = $msg.json_encode($ctx);

            return ($ctx['faltan'] ?? null) === ['cpnu' => 2, 'portal' => 0]
                && ($ctx['casos'] ?? null) === 3
                && ! str_contains($todo, substr(self::R1, 0, 21))
                && ! str_contains($todo, substr(self::R2, 0, 21))
                && ! str_contains($todo, substr(self::R3, 0, 21));
        });
        $res = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        $this->assertFalse($res['a_tiempo']);
        $this->assertSame(['cpnu' => 1, 'portal' => 3], $res['consultados']);
    }

    public function test_verificacion_avisa_si_los_casos_no_caben_en_una_hora(): void
    {
        Log::spy();
        config(['fuentes.barrido.segundos_por_caso' => 1800]); // caben 2 casos por hora
        Carbon::setTestNow($this->bogota('2026-11-26 07:00')); // seguidos antes del barrido
        foreach ([self::R1, self::R2, self::R3] as $r) {
            $caso = $this->caso($r);
            $this->revision($caso, 'cpnu', $this->bogota('2026-11-26 08:05'));
            $this->revision($caso, 'portal', $this->bogota('2026-11-26 08:06'));
        }
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));

        $this->artisan('procesalia:verificar-barrido')->assertSuccessful();

        $res = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        $this->assertTrue($res['a_tiempo']);
        $this->assertSame(2, $res['capacidad']);
        $this->assertTrue($res['excede_capacidad']);
        Log::shouldHaveReceived('critical')->once()->withArgs(fn ($msg, $ctx = []) => ($ctx['excede_capacidad'] ?? null) === true && ($ctx['capacidad'] ?? null) === 2);
    }

    public function test_la_verificacion_no_cuenta_casos_activados_despues_de_las_8(): void
    {
        Log::spy();
        Carbon::setTestNow($this->bogota('2026-11-26 07:00'));
        $a = $this->caso(self::R1);
        Carbon::setTestNow($this->bogota('2026-11-26 08:30'));
        $this->caso(self::R2); // empezó a seguirse durante el barrido: no estaba en él
        $this->revision($a, 'cpnu', $this->bogota('2026-11-26 08:05'));
        $this->revision($a, 'portal', $this->bogota('2026-11-26 08:06'));
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));

        $this->artisan('procesalia:verificar-barrido')->assertSuccessful();

        Log::shouldNotHaveReceived('critical');
        $res = Cache::get(BarridoMatutino::CLAVE_RESULTADO);
        $this->assertSame(1, $res['casos']);
        $this->assertTrue($res['a_tiempo']);
    }

    public function test_capacidad_con_el_ritmo_de_produccion(): void
    {
        // 10 s por caso con un worker: 360 casos por hora; 167 casos tardan unos 28 min.
        config(['fuentes.barrido.segundos_por_caso' => 10]);
        $this->assertSame(360, BarridoMatutino::capacidadPorHora());
        $this->assertSame(28, BarridoMatutino::minutosEstimados(167));
    }
}
