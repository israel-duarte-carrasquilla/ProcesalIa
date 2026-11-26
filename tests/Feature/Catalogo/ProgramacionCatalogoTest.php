<?php

namespace Tests\Feature\Catalogo;

use Illuminate\Console\Scheduling\Event as EventoProgramado;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Programación del catálogo (Plan 2c, Task 8), en hora de Bogotá y solo con RECOLECCION_ACTIVA. */
class ProgramacionCatalogoTest extends TestCase
{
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

    private function corre(string $comando, string $bogota): bool
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
        foreach ($this->app->make(Schedule::class)->events() as $e) {
            /** @var EventoProgramado $e */
            if (str_contains((string) $e->command, $comando) && $e->isDue($this->app) && $e->filtersPass($this->app)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> 'D HH:MM' de la semana del 2026-11-23 (lunes) en que corre, cada 30 min */
    private function semana(string $comando): array
    {
        $out = [];
        for ($d = 23; $d <= 29; $d++) {
            for ($m = 0; $m < 24 * 60; $m += 30) {
                $t = sprintf('2026-11-%02d %02d:%02d', $d, intdiv($m, 60), $m % 60);
                if ($this->corre($comando, $t)) {
                    $out[] = substr($t, 8);
                }
            }
        }

        return $out;
    }

    public function test_catalogo_del_portal_cada_domingo_a_las_3(): void
    {
        $this->assertSame(['29 03:00'], $this->semana('procesalia:importar-catalogo-portal'));
        // Un cron atrasado dentro de la franja igual corre, una sola vez.
        $this->assertTrue($this->corre('procesalia:importar-catalogo-portal', '2026-12-06 03:07'));
        $this->assertFalse($this->corre('procesalia:importar-catalogo-portal', '2026-12-06 03:08'));
    }

    public function test_aprender_y_generar_prefijos_cada_dia_antes_de_la_primera_corrida(): void
    {
        $dias = array_map(fn ($d) => "{$d} 06:00", range(23, 29));
        $this->assertSame($dias, $this->semana('procesalia:aprender-despachos'));
        $this->assertTrue($this->corre('procesalia:generar-prefijos', '2026-11-26 06:20'));
        $this->assertFalse($this->corre('procesalia:generar-prefijos', '2026-11-26 06:00'));
        $this->assertFalse($this->corre('procesalia:generar-prefijos', '2026-11-26 06:31'));
    }

    public function test_todo_depende_de_recoleccion_activa(): void
    {
        config(['fuentes.recoleccion.activa' => false]);

        $this->assertFalse($this->corre('procesalia:importar-catalogo-portal', '2026-11-29 03:00'));
        $this->assertFalse($this->corre('procesalia:aprender-despachos', '2026-11-26 06:00'));
        $this->assertFalse($this->corre('procesalia:generar-prefijos', '2026-11-26 06:20'));
    }
}
