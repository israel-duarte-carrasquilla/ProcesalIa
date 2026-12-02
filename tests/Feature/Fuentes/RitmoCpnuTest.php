<?php

namespace Tests\Feature\Fuentes;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\RitmoCpnu;
use App\Fuentes\PausaCompartida;
use App\Fuentes\Portal\ClientePortal;
use App\Recoleccion\LimiteCpnu;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ritmo adaptativo de CPNU (Plan 2c, Task 11): la pausa empieza en CPNU_PAUSA_MS, baja 10 % por
 * cada CPNU_RITMO_HORAS sin 403/429 hasta CPNU_PAUSA_MIN_MS, y sube de inmediato a
 * max(actual × 2, CPNU_PAUSA_MS) con un límite. Estado en la caché (compartido por los workers).
 */
class RitmoCpnuTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 12:00:00');
        config(['fuentes.cpnu.pausa_ms' => 5000, 'fuentes.cpnu.pausa_min_ms' => 1500, 'fuentes.cpnu.ritmo_horas' => 2]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_empieza_en_la_pausa_configurada(): void
    {
        $this->assertSame(5000, RitmoCpnu::pausaMs());
    }

    public function test_baja_10_por_ciento_por_cada_paso_sin_limite_hasta_el_piso(): void
    {
        RitmoCpnu::pausaMs(); // inicia el estado
        Carbon::setTestNow(now()->addMinutes(119));
        $this->assertSame(5000, RitmoCpnu::pausaMs());
        Carbon::setTestNow(now()->addMinute()); // 2 h
        $this->assertSame(4500, RitmoCpnu::pausaMs());
        Carbon::setTestNow(now()->addHours(2)); // 4 h
        $this->assertSame(4050, RitmoCpnu::pausaMs());
        Carbon::setTestNow(now()->addDays(3));
        $this->assertSame(1500, RitmoCpnu::pausaMs());
    }

    public function test_un_limite_la_sube_de_inmediato_al_doble_o_a_la_base(): void
    {
        RitmoCpnu::pausaMs();
        Carbon::setTestNow(now()->addDays(3)); // en el piso: 1500
        LimiteCpnu::activar();
        $this->assertSame(5000, RitmoCpnu::pausaMs()); // max(3000, 5000)
        $this->assertTrue(LimiteCpnu::activo());

        // Vence el enfriamiento; otro límite: el doble de la actual.
        Carbon::setTestNow(now()->addMinutes(20));
        LimiteCpnu::activar();
        $this->assertSame(10000, RitmoCpnu::pausaMs());
        // Y el descenso vuelve a contar desde el límite.
        Carbon::setTestNow(now()->addHours(2));
        $this->assertSame(9000, RitmoCpnu::pausaMs());
    }

    public function test_dos_avisos_del_mismo_limite_no_la_duplican_dos_veces(): void
    {
        LimiteCpnu::activar();
        LimiteCpnu::activar(); // mismo enfriamiento en curso
        $this->assertSame(10000, RitmoCpnu::pausaMs());
    }

    public function test_si_cambia_cpnu_pausa_ms_el_estado_se_reinicia(): void
    {
        RitmoCpnu::pausaMs();
        Carbon::setTestNow(now()->addHours(4));
        config(['fuentes.cpnu.pausa_ms' => 3000]);
        $this->assertSame(3000, RitmoCpnu::pausaMs());
    }

    public function test_el_piso_nunca_supera_la_base(): void
    {
        config(['fuentes.cpnu.pausa_ms' => 0]);
        $this->assertSame(0, RitmoCpnu::pausaMs());
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame(0, RitmoCpnu::pausaMs());
    }

    public function test_capacidad_diaria_con_pausa_y_latencia_medida(): void
    {
        // Sin latencia medida: se usa la por defecto (1000 ms).
        $this->assertSame((int) floor(86400 * 0.9 / 6.0), RitmoCpnu::capacidadDiaria());
        RitmoCpnu::registrarPeticion(500);
        $this->assertSame(500, RitmoCpnu::latenciaMs());
        $this->assertSame((int) floor(86400 * 0.9 / 5.5), RitmoCpnu::capacidadDiaria());
        // Media móvil: 0.8 × 500 + 0.2 × 1500 = 700.
        RitmoCpnu::registrarPeticion(1500);
        $this->assertSame(700, RitmoCpnu::latenciaMs());
    }

    public function test_el_cliente_usa_la_pausa_actual_entre_peticiones_aunque_sean_instancias_distintas(): void
    {
        config(['fuentes.cpnu.pausa_ms' => 300, 'fuentes.cpnu.pausa_min_ms' => 300, 'fuentes.cpnu.reintento_ms' => 0]);
        Http::fake(['*' => Http::response(['procesos' => [], 'paginacion' => ['cantidadPaginas' => 1]], 200)]);

        $t0 = microtime(true);
        (new ClienteCpnu)->buscarPorRadicado('05001310300120240000100');
        (new ClienteCpnu)->buscarPorRadicado('05001310300120240000200');
        $ms = (microtime(true) - $t0) * 1000;

        $this->assertGreaterThanOrEqual(290, $ms);
        $this->assertNotNull(RitmoCpnu::latenciaMs());
    }

    // ------------------------------------------------------------------ revisión (Task 11, fix)

    public function test_la_pausa_tiene_tope_de_20_s_por_el_timeout_del_lote(): void
    {
        config(['fuentes.cpnu.pausa_ms' => 15000]);
        RitmoCpnu::limitado(); // 30 000 → tope
        $this->assertSame(20000, RitmoCpnu::pausaMs());
    }

    public function test_por_defecto_la_base_es_5000_y_el_piso_1500(): void
    {
        $c = (require config_path('fuentes.php'))['cpnu'];
        $this->assertSame(1500, $c['pausa_min_ms']);
        $this->assertLessThan($c['pausa_ms'], $c['pausa_min_ms']);
        $this->assertMatchesRegularExpression("/env\\('CPNU_PAUSA_MS', 5000\\)/", file_get_contents(config_path('fuentes.php')));
        $env = file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString("CPNU_PAUSA_MS=5000\n", $env);
        $this->assertStringContainsString("CPNU_PAUSA_MIN_MS=1500\n", $env);
    }

    public function test_una_falla_de_conexion_tambien_cuenta_como_peticion_y_los_reintentos_respetan_la_pausa(): void
    {
        config(['fuentes.cpnu.pausa_ms' => 300, 'fuentes.cpnu.pausa_min_ms' => 300, 'fuentes.cpnu.reintento_ms' => 0, 'fuentes.cpnu.reintentos' => 1]);
        Http::fake(fn () => throw new ConnectionException('caída'));

        $t0 = microtime(true);
        try {
            (new ClienteCpnu)->buscarPorRadicado('05001310300120240000100');
            $this->fail('debía fallar');
        } catch (ErrorFuente) {
        }
        $this->assertGreaterThanOrEqual(290, (microtime(true) - $t0) * 1000, 'el reintento esperó la pausa');
        $this->assertGreaterThan(0, RitmoCpnu::esperaMs(), 'la falla quedó como última petición');
        $this->assertNull(RitmoCpnu::latenciaMs(), 'sin respuesta no hay latencia');
    }

    public function test_el_portal_pausa_entre_peticiones_de_instancias_distintas(): void
    {
        config(['fuentes.portal.pausa_ms' => 300, 'fuentes.portal.reintento_ms' => 0]);
        Http::fake(['*' => Http::response('<html></html>', 200)]);

        $t0 = microtime(true);
        try {
            (new ClientePortal)->buscar('05001310300120240000100');
        } catch (\Throwable) {
        }
        try {
            (new ClientePortal)->buscar('05001310300120240000200');
        } catch (\Throwable) {
        }

        $this->assertGreaterThanOrEqual(290, (microtime(true) - $t0) * 1000);
        $this->assertSame(2, count(Http::recorded()));
    }

    public function test_fuentes_no_depende_de_recoleccion(): void
    {
        foreach (glob(app_path('Fuentes/*/*.php')) ?: [] as $f) {
            $this->assertStringNotContainsString('App\\Recoleccion\\', file_get_contents($f), basename($f));
        }
    }

    public function test_dos_peticiones_a_la_vez_no_pasan_las_dos_la_pausa(): void
    {
        // La reserva del turno es atómica (lock): la segunda espera la pausa entera desde la primera.
        $primera = PausaCompartida::reservarMs('portal', 500);
        $segunda = PausaCompartida::reservarMs('portal', 500);
        $tercera = PausaCompartida::reservarMs('portal', 500);

        $this->assertSame(0, $primera);
        $this->assertGreaterThanOrEqual(490, $segunda);
        $this->assertGreaterThanOrEqual(990, $tercera);
        // Cada canal (fuente) va aparte.
        $this->assertSame(0, PausaCompartida::reservarMs('cpnu', 500));
    }

    public function test_la_reserva_usa_un_lock_de_la_fuente(): void
    {
        $lock = Cache::lock(PausaCompartida::claveLock('portal'), 10);
        $this->assertTrue($lock->get());
        $t0 = microtime(true);
        PausaCompartida::reservarMs('portal', 100); // espera el lock (tope corto) y sigue
        $this->assertGreaterThanOrEqual(PausaCompartida::ESPERA_LOCK_S * 1000 - 50, (microtime(true) - $t0) * 1000);
        $lock->release();
    }
}
