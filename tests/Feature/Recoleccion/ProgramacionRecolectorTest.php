<?php

namespace Tests\Feature\Recoleccion;

use Illuminate\Console\Scheduling\Event as EventoProgramado;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Programación del recolector desde el Plan 2c (Task 5), en hora de Bogotá:
 * - días hábiles: corrida de estados a las 07, 08, 09, 12, 14, 15, 16, 17 y 19; verificación a
 *   las 09:50;
 * - cada evento corre una vez dentro de una franja de 10 minutos (un cron atrasado no la pierde);
 * - fines de semana y festivos: una corrida de estados a las 09:00 (decisión del dueño) y la
 *   verificación 1 a 1 de todos los casos (confirmación continua, cada hora);
 * - todos los días, cada hora: confirmación continua;
 * - todo solo con RECOLECCION_ACTIVA; ya no hay recolección completa de cada hora ni barrido de
 *   las 08:00.
 */
class ProgramacionRecolectorTest extends TestCase
{
    private const HORAS_HABIL = [7, 8, 9, 12, 14, 15, 16, 17, 19];

    protected function setUp(): void
    {
        parent::setUp();
        config(['fuentes.recoleccion.activa' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<EventoProgramado> */
    private function eventos(string $comando): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (EventoProgramado $e) => str_contains((string) $e->command, $comando),
        ));
    }

    /** ¿Corre el comando en ese momento (hora de Bogotá)? */
    private function corre(string $comando, string $bogota): bool
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
        foreach ($this->eventos($comando) as $e) {
            if ($e->isDue($this->app) && $e->filtersPass($this->app)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> horas (Bogotá) del día en que corre */
    private function horas(string $comando, string $dia): array
    {
        return array_values(array_filter(range(0, 23), fn (int $h) => $this->corre($comando, sprintf('%s %02d:00', $dia, $h))
            || $this->corre($comando, sprintf('%s %02d:30', $dia, $h))));
    }

    public function test_corrida_de_estados_en_dia_habil_a_las_horas_del_dueno(): void
    {
        $this->assertSame(self::HORAS_HABIL, $this->horas('procesalia:corrida-estados', '2026-11-26')); // jueves
        $this->assertFalse($this->corre('procesalia:corrida-estados', '2026-11-26 07:30'));
        // 07:00 UTC no es 07:00 en Bogotá.
        Carbon::setTestNow(Carbon::parse('2026-11-26 07:00', 'UTC'));
        $this->assertFalse(collect($this->eventos('procesalia:corrida-estados'))->contains(fn ($e) => $e->isDue($this->app) && $e->filtersPass($this->app)));
    }

    public function test_corrida_de_estados_en_sabado_domingo_y_festivo_solo_a_las_9(): void
    {
        $this->assertSame([9], $this->horas('procesalia:corrida-estados', '2026-11-28')); // sábado
        $this->assertSame([9], $this->horas('procesalia:corrida-estados', '2026-11-29')); // domingo
        $this->assertSame([9], $this->horas('procesalia:corrida-estados', '2026-12-08')); // martes festivo
    }

    public function test_la_corrida_de_estados_encola_por_defecto(): void
    {
        foreach ($this->eventos('procesalia:corrida-estados') as $e) {
            $this->assertStringNotContainsString('--inline', (string) $e->command);
            $this->assertTrue($e->withoutOverlapping);
        }
        $this->assertCount(2, $this->eventos('procesalia:corrida-estados'));
    }

    public function test_verificacion_a_las_9_50_solo_en_dia_habil(): void
    {
        $this->assertTrue($this->corre('procesalia:verificar-barrido', '2026-11-26 09:50'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido', '2026-11-26 09:00'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido', '2026-11-26 10:00'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido', '2026-11-28 09:50'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido', '2026-12-08 09:50'));
    }

    // ------------------------------------------------------------------ franja de 10 minutos, una vez por franja

    public function test_un_cron_atrasado_dentro_de_la_franja_igual_corre_una_sola_vez(): void
    {
        // El cron del hosting llegó tarde: 08:07 en vez de 08:00.
        $this->assertTrue($this->corre('procesalia:corrida-estados', '2026-11-26 08:07'));
        // Segunda invocación en la misma franja: no hace nada.
        $this->assertFalse($this->corre('procesalia:corrida-estados', '2026-11-26 08:08'));
        // Fuera de la franja (08:10 en adelante) no corre.
        $this->assertFalse($this->corre('procesalia:corrida-estados', '2026-11-26 09:10'));
        // La franja siguiente sí.
        $this->assertTrue($this->corre('procesalia:corrida-estados', '2026-11-26 09:09'));
    }

    public function test_cada_evento_programado_tiene_su_franja(): void
    {
        $this->assertTrue($this->corre('procesalia:corrida-estados', '2026-11-28 09:05')); // sábado
        $this->assertFalse($this->corre('procesalia:corrida-estados', '2026-11-28 09:06'));
        $this->assertTrue($this->corre('procesalia:verificar-barrido', '2026-11-26 09:57'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido', '2026-11-26 09:58'));
        $this->assertTrue($this->corre('procesalia:confirmar-casos', '2026-11-26 13:39'));
        $this->assertFalse($this->corre('procesalia:confirmar-casos', '2026-11-26 13:39'));
        $this->assertFalse($this->corre('procesalia:confirmar-casos', '2026-11-26 13:40'));
    }

    public function test_confirmacion_continua_cada_hora_todos_los_dias(): void
    {
        $this->assertSame(range(0, 23), $this->horas('procesalia:confirmar-casos', '2026-11-26'));
        $this->assertSame(range(0, 23), $this->horas('procesalia:confirmar-casos', '2026-11-28'));
        $this->assertSame(range(0, 23), $this->horas('procesalia:confirmar-casos', '2026-12-08'));
        $this->assertCount(1, $this->eventos('procesalia:confirmar-casos'));
        $this->assertTrue($this->eventos('procesalia:confirmar-casos')[0]->withoutOverlapping);
    }

    public function test_todo_depende_de_recoleccion_activa(): void
    {
        config(['fuentes.recoleccion.activa' => false]);

        $this->assertSame([], $this->horas('procesalia:corrida-estados', '2026-11-26'));
        $this->assertSame([], $this->horas('procesalia:corrida-estados', '2026-11-28'));
        $this->assertFalse($this->corre('procesalia:verificar-barrido', '2026-11-26 09:50'));
        $this->assertSame([], $this->horas('procesalia:confirmar-casos', '2026-11-26'));
        $this->assertSame([], $this->horas('procesalia:confirmar-casos', '2026-11-28'));
    }

    public function test_ya_no_hay_recoleccion_completa_de_cada_hora_ni_barrido_de_las_8(): void
    {
        $this->assertSame([], $this->eventos('procesalia:recolectar'));
        $this->assertSame([], $this->eventos('procesalia:barrido-matutino'));
    }

    public function test_si_el_comando_falla_la_franja_se_libera_y_otro_minuto_lo_reintenta(): void
    {
        $this->assertTrue($this->corre('procesalia:corrida-estados', '2026-11-26 08:02'));
        foreach ($this->eventos('procesalia:corrida-estados') as $e) {
            $e->exitCode = 1; // el comando lanzó
            $e->callAfterCallbacks($this->app);
        }

        $this->assertTrue($this->corre('procesalia:corrida-estados', '2026-11-26 08:03'));
        $this->assertFalse($this->corre('procesalia:corrida-estados', '2026-11-26 08:04'));
    }

    public function test_si_el_comando_termina_bien_la_franja_queda_tomada(): void
    {
        $this->assertTrue($this->corre('procesalia:confirmar-casos', '2026-11-26 11:31'));
        foreach ($this->eventos('procesalia:confirmar-casos') as $e) {
            $e->exitCode = 0;
            $e->callAfterCallbacks($this->app);
        }

        $this->assertFalse($this->corre('procesalia:confirmar-casos', '2026-11-26 11:32'));
    }
}
