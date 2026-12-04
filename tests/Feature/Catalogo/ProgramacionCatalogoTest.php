<?php

namespace Tests\Feature\Catalogo;

use Illuminate\Console\Scheduling\Event as EventoProgramado;
use Illuminate\Console\Scheduling\Schedule;
use App\Recoleccion\TandaPrefijos;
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
        $this->assertFalse($this->corre('procesalia:generar-prefijos', '2026-11-26 06:50'));
    }

    /** @return list<string> 'HH:MM' de las 06:00-06:59 del jueves 26 en que corre */
    private function minutosDeLasSeis(string $comando): array
    {
        $out = [];
        for ($m = 0; $m < 60; $m++) {
            $t = sprintf('06:%02d', $m);
            if ($this->corre($comando, "2026-11-26 {$t}")) {
                $out[] = $t;
            }
        }

        return $out;
    }

    public function test_generar_prefijos_va_en_tandas_que_terminan_antes_del_siguiente_cron_de_5_minutos(): void
    {
        // El hosting dispara el cron cada 5 min y ese disparo corre schedule:run cada minuto hasta
        // terminar: una corrida larga (06:20-06:50) lo dejaba vivo y los disparos de las 06:25-06:45
        // no corrían nada (sonda de fuentes, novedades). Las tandas empiezan en los primeros minutos
        // de cada disparo (con margen por cron atrasado).
        $this->assertSame(['06:20', '06:21', '06:22', '06:25', '06:26', '06:27', '06:30', '06:31', '06:32',
            '06:35', '06:36', '06:37', '06:40', '06:41', '06:42', '06:45', '06:46', '06:47'], $this->minutosDeLasSeis('procesalia:generar-prefijos'));
        $evento = collect($this->app->make(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'procesalia:generar-prefijos'));
        $this->assertStringContainsString('--tanda', (string) $evento->command);
        $this->assertTrue($evento->withoutOverlapping); // una tanda a la vez
    }

    public function test_cada_tanda_termina_antes_del_minuto_4_de_su_disparo_y_reparte_el_tope_de_busquedas(): void
    {
        $fin = fn (string $t) => TandaPrefijos::hasta(Carbon::parse("2026-11-26 {$t}", 'America/Bogota'))->setTimezone('America/Bogota')->format('H:i');
        $this->assertSame('06:24', $fin('06:20'));
        $this->assertSame('06:29', $fin('06:27'));
        $this->assertSame('06:49', $fin('06:45'));
        // El tope diario de búsquedas (300) se reparte entre las 6 tandas.
        $this->assertSame(50, TandaPrefijos::maxBusquedas());
        config(['fuentes.catalogo.generar_prefijos_hasta' => '06:47']);
        $this->assertSame('06:47', $fin('06:45')); // nunca después de la hora límite
    }

    public function test_todo_depende_de_recoleccion_activa(): void
    {
        config(['fuentes.recoleccion.activa' => false]);

        $this->assertFalse($this->corre('procesalia:importar-catalogo-portal', '2026-11-29 03:00'));
        $this->assertFalse($this->corre('procesalia:aprender-despachos', '2026-11-26 06:00'));
        $this->assertFalse($this->corre('procesalia:generar-prefijos', '2026-11-26 06:20'));
    }
}
