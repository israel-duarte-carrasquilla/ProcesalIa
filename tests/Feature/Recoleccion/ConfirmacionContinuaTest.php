<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Revision;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\ConfirmacionContinua;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Confirmación continua (Plan 2c, Task 5): reemplaza la recolección completa de cada hora. Cada
 * hora, un lote de los casos confirmados hace más tiempo, del tamaño justo para que todos se
 * confirmen al menos una vez al día (hábil: casos/24; fin de semana o festivo: casos/20, la
 * verificación 1 a 1), con tope de capacidad y aviso del déficit. Datos sintéticos.
 */
class ConfirmacionContinuaTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R = ['05001310300120240000100', '05001310300120240000200', '05001310300120240000300', '05001310300120240000400'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['fuentes.recoleccion.lote' => 10, 'fuentes.confirmacion.segundos_por_caso' => 20]);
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

    /** @return list<Caso> */
    private function casos(int $n): array
    {
        $org = $this->organizacionActiva();
        $u = $this->usuarioDe($org, Rol::AdminOrganizacion);

        return array_map(function (string $r) use ($org, $u) {
            $this->seguir($org, $u, $r);

            return Caso::where('radicado_base', substr($r, 0, 21))->firstOrFail();
        }, array_slice(self::R, 0, $n));
    }

    private function revision(Caso $caso, string $fuente, string $bogota, string $resultado = 'ok', int $ms = 1000, ?string $modo = null): void
    {
        Revision::create(['fuente' => $fuente, 'caso_id' => $caso->id, 'inicio' => $this->bogota($bogota), 'resultado' => $resultado,
            'duracion_ms' => $ms, 'error_tipo' => $resultado === 'error' ? 'http' : null, 'modo' => $modo]);
    }

    /** @return list<int> casos encolados en la cola dada (CPNU: recoleccion), en orden */
    private function encolados(string $cola = 'recoleccion'): array
    {
        return Queue::pushed(RecolectarLote::class)->filter(fn (RecolectarLote $j) => $j->queue === $cola)
            ->flatMap(fn (RecolectarLote $j) => $j->casoIds)->values()->all();
    }

    // ------------------------------------------------------------------ día hábil

    public function test_en_dia_habil_encola_casos_entre_24_los_menos_confirmados_por_cpnu_primero(): void
    {
        config(['fuentes.confirmacion.horas_habil' => 2]); // 4 casos / 2 = 2 por hora
        Carbon::setTestNow($this->bogota('2026-11-26 10:30')); // jueves hábil
        [$a, $b, $c, $d] = $this->casos(4);
        $this->revision($a, 'cpnu', '2026-11-26 07:00');
        $this->revision($b, 'cpnu', '2026-11-25 07:00');
        $this->revision($b, 'portal', '2026-11-26 09:00');
        $this->revision($c, 'cpnu', '2026-11-26 09:00', 'error'); // falla: C nunca se confirmó bien
        $this->revision($d, 'cpnu', '2026-11-26 08:00');
        $this->revision($d, 'portal', '2026-11-20 08:00'); // el portal viejo no cuenta en día hábil

        $res = app(ConfirmacionContinua::class)->despachar();

        $this->assertSame([$c->id, $b->id], $this->encolados());
        // Task 11: solo CPNU (revisión ligera); el portal no va en la confirmación de un día hábil.
        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['cpnu'] && $j->ligera && ! $j->prioritaria);
        Queue::assertNotPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->queue === 'portal');
        $this->assertTrue($res['habil']);
        $this->assertSame(4, $res['casos']);
        $this->assertSame(2, $res['necesarios']);
        $this->assertSame(2, $res['encolados']);
        $this->assertSame(0, $res['deficit']);
    }

    public function test_la_hora_siguiente_no_repite_los_casos_aun_en_cola(): void
    {
        config(['fuentes.confirmacion.horas_habil' => 4]); // 1 por hora
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        [$a, $b] = $this->casos(2);
        $this->revision($b, 'cpnu', '2026-11-26 07:00');

        app(ConfirmacionContinua::class)->despachar();
        Carbon::setTestNow($this->bogota('2026-11-26 11:30'));
        app(ConfirmacionContinua::class)->despachar(); // el lote de A aún no corrió

        $this->assertSame([$a->id, $b->id], $this->encolados());
    }

    public function test_el_tamano_por_defecto_cubre_todos_los_casos_en_24_horas_redondeando_hacia_arriba(): void
    {
        // Capacidad: 90 % de la hora (3240 s) menos el canal que usaron los otros lotes, entre t_caso.
        $this->assertSame(['necesarios' => 1, 'capacidad' => 162], ConfirmacionContinua::tamano(1, true, 20.0));
        $this->assertSame(['necesarios' => 8, 'capacidad' => 162], ConfirmacionContinua::tamano(170, true, 20.0));
        $this->assertSame(['necesarios' => 9, 'capacidad' => 162], ConfirmacionContinua::tamano(170, false, 20.0));
        // 7000 casos: 292 por hora; con 20 s por caso caben 162.
        $this->assertSame(['necesarios' => 292, 'capacidad' => 162], ConfirmacionContinua::tamano(7000, true, 20.0));
        $this->assertSame(['necesarios' => 0, 'capacidad' => 162], ConfirmacionContinua::tamano(0, true, 20.0));
        // La prioritaria y lo por radicado usaron 1620 s del canal la hora anterior: queda la mitad.
        $this->assertSame(['necesarios' => 292, 'capacidad' => 81], ConfirmacionContinua::tamano(7000, true, 20.0, 1620));
        $this->assertSame(['necesarios' => 292, 'capacidad' => 0], ConfirmacionContinua::tamano(7000, true, 20.0, 5000));
    }

    public function test_la_meta_es_todos_los_casos_cada_dia_sin_confirmacion_cada_dias(): void
    {
        // Task 11: CONFIRMACION_CADA_DIAS ya no existe; aunque quede en la configuración, se ignora.
        config(['fuentes.confirmacion.cada_dias' => 2]);

        $this->assertSame(292, ConfirmacionContinua::tamano(7000, true, 6.0)['necesarios']); // 7000 / 24
        $this->assertSame(350, ConfirmacionContinua::tamano(7000, false, 6.0)['necesarios']); // fin de semana: / 20
        // Con la revisión ligera (6 s por caso) caben 540 por hora: 10 000 casos (417 por hora) caben.
        $this->assertSame(['necesarios' => 417, 'capacidad' => 540], ConfirmacionContinua::tamano(10000, true, 6.0));
    }

    public function test_descuenta_el_canal_usado_por_los_demas_lotes_la_hora_anterior(): void
    {
        Log::spy();
        config(['fuentes.confirmacion.horas_habil' => 1, 'fuentes.confirmacion.segundos_por_caso' => 810]); // caben 4 por hora
        Carbon::setTestNow($this->bogota('2026-11-26 09:30'));
        CanalCpnu::registrarUso(CanalCpnu::OTROS, 1620); // 08:30: prioritaria y por radicado
        CanalCpnu::registrarUso(CanalCpnu::CONFIRMACION, 3000); // la propia confirmación no se descuenta
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        $this->casos(4);

        $res = app(ConfirmacionContinua::class)->despachar();

        $this->assertSame(1620, $res['usado_otros_s']);
        $this->assertSame(2, $res['capacidad']);
        $this->assertSame(2, $res['encolados']);
        $this->assertSame(2, $res['deficit']);
    }

    public function test_descuenta_los_lotes_de_confirmacion_aun_en_cola(): void
    {
        Log::spy();
        config(['queue.default' => 'database', 'fuentes.confirmacion.horas_habil' => 1, 'fuentes.recoleccion.lote' => 1]);
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        $this->casos(4);
        foreach ([1, 2] as $i) {
            DB::table('jobs')->insert(['queue' => 'recoleccion', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
                'payload' => json_encode(['displayName' => 'RecolectarLote:'.RecolectarLote::CONFIRMACION])]);
        }
        config(['fuentes.confirmacion.segundos_por_caso' => 1080]); // caben 3

        $res = app(ConfirmacionContinua::class)->despachar();

        $this->assertSame(2, $res['atraso']);
        $this->assertSame(1, $res['encolados']); // 3 de capacidad menos 2 en cola
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'atraso') && ($ctx['casos_en_cola'] ?? null) === 2);
    }

    public function test_los_lotes_de_confirmacion_llevan_su_proposito_y_se_sueltan_al_hacerse(): void
    {
        config(['fuentes.confirmacion.horas_habil' => 4]);
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        [$a, $b] = $this->casos(2);
        $this->revision($b, 'cpnu', '2026-11-26 07:00');

        app(ConfirmacionContinua::class)->despachar();
        $lote = Queue::pushed(RecolectarLote::class)->sole();
        $this->assertSame(RecolectarLote::CONFIRMACION, $lote->proposito);
        $lote->hecho($a->id); // el lote corrió
        // A sigue siendo el más viejo (Queue::fake no corre CPNU), pero ya no está en cola: se vuelve a encolar.
        app(ConfirmacionContinua::class)->despachar();

        $this->assertSame([$a->id, $a->id], $this->encolados());
    }

    // ------------------------------------------------------------------ fin de semana y festivo

    public function test_en_sabado_verifica_todos_1_a_1_cpnu_ligera_y_el_portal_aparte(): void
    {
        config(['fuentes.confirmacion.horas_no_habil' => 2]);
        Carbon::setTestNow($this->bogota('2026-11-28 03:30')); // sábado de madrugada: cualquier hora
        [$a, $b, $c, $d] = $this->casos(4);
        foreach ([$a, $b, $c, $d] as $caso) {
            $this->revision($caso, 'cpnu', '2026-11-27 10:00');
            $this->revision($caso, 'portal', '2026-11-27 10:00');
        }
        $this->revision($d, 'cpnu', '2026-11-27 18:00');
        $this->revision($c, 'portal', '2026-11-27 18:00');
        $this->revision($a, 'cpnu', '2026-11-27 18:00');
        $this->revision($a, 'portal', '2026-11-27 18:00');

        $res = app(ConfirmacionContinua::class)->despachar();

        // CPNU (ligera): los de CPNU más vieja, B y C. Portal (cola portal, sin el canal de CPNU): B y D.
        $this->assertSame([$b->id, $c->id], $this->encolados());
        $this->assertSame([$b->id, $d->id], $this->encolados('portal'));
        $this->assertFalse($res['habil']);
        $this->assertSame(2, $res['portal_encolados']);
        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['cpnu'] && $j->ligera);
        Queue::assertPushedOn('portal', RecolectarLote::class, fn (RecolectarLote $j) => $j->fuentes === ['portal']);
    }

    public function test_por_defecto_el_fin_de_semana_divide_entre_20_y_el_festivo_tambien(): void
    {
        Carbon::setTestNow($this->bogota('2026-12-08 12:30')); // martes festivo
        $this->casos(1);

        $res = app(ConfirmacionContinua::class)->despachar();

        $this->assertFalse($res['habil']);
        $this->assertSame(20, $res['horas']);
        $this->assertSame(1, $res['encolados']);
    }

    // ------------------------------------------------------------------ capacidad

    public function test_si_no_cabe_en_la_hora_encola_la_capacidad_y_avisa_el_deficit(): void
    {
        Log::spy();
        config(['fuentes.confirmacion.horas_habil' => 1, 'fuentes.confirmacion.segundos_por_caso' => 1620]); // caben 2 por hora
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        $this->casos(4);

        $res = app(ConfirmacionContinua::class)->despachar();

        $this->assertSame(4, $res['necesarios']);
        $this->assertSame(2, $res['capacidad']);
        $this->assertSame(2, $res['encolados']);
        $this->assertSame(2, $res['deficit']);
        $this->assertCount(2, $this->encolados());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'capacidad')
            && ($ctx['deficit_por_hora'] ?? null) === 2 && ($ctx['casos'] ?? null) === 4 && ($ctx['capacidad_por_hora'] ?? null) === 2);
        $this->assertSame(2, Cache::get(ConfirmacionContinua::CLAVE_RESULTADO)['deficit']);
        $this->assertSame(2, ConfirmacionContinua::deficitMaximoDelDia('2026-11-26'));
    }

    public function test_con_capacidad_menor_que_un_caso_encola_igual_uno_y_avisa(): void
    {
        Log::spy();
        config(['fuentes.confirmacion.segundos_por_caso' => 99999]);
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        $this->casos(1);

        $res = app(ConfirmacionContinua::class)->despachar();

        $this->assertSame(1, $res['encolados']);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_con_deficit_van_primero_los_casos_con_el_refresco_semanal_vencido(): void
    {
        Log::spy();
        config(['fuentes.confirmacion.horas_habil' => 1, 'fuentes.confirmacion.segundos_por_caso' => 1620]); // caben 2
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        [$a, $b, $c, $d] = $this->casos(4);
        $this->revision($a, 'cpnu', '2026-11-25 08:00');
        $this->revision($b, 'cpnu', '2026-11-25 09:00');
        $this->revision($c, 'cpnu', '2026-11-26 07:00');
        $this->revision($d, 'cpnu', '2026-11-26 08:00');
        $inst = fn (Caso $k, array $campos) => Instancia::create(['caso_id' => $k->id, 'radicado' => $k->radicado_base.'00', 'cod_despacho' => substr($k->radicado_base, 0, 12),
            'cpnu_id_proceso' => (string) $k->id] + $campos);
        $inst($a, ['refresco_completo_at' => now()->subDay()]);
        $inst($b, ['refresco_completo_at' => now()->subDay()]);
        $inst($c, ['refresco_completo_at' => now()->subDays(9)]);            // vencido
        $inst($d, ['refresco_completo_at' => null, 'created_at' => now()->subDays(10)]); // nunca, y vieja

        app(ConfirmacionContinua::class)->despachar();

        $this->assertSame([$c->id, $d->id], $this->encolados());
    }

    public function test_los_segundos_por_caso_salen_de_la_duracion_de_las_revisiones_ligeras(): void
    {
        config(['fuentes.confirmacion.segundos_por_caso' => 6]);
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        [$a] = $this->casos(1);
        // Pocas muestras ligeras: el valor por defecto (6 s).
        $this->revision($a, 'cpnu', '2026-11-26 09:00', 'ok', 30000, 'ligera');
        for ($i = 0; $i < ConfirmacionContinua::MIN_MUESTRAS; $i++) {
            $this->revision($a, 'cpnu', '2026-11-26 09:00', 'ok', 20000); // completas (prioritaria): no cuentan
        }
        $this->assertSame(6.0, ConfirmacionContinua::segundosPorCaso());

        for ($i = 0; $i < ConfirmacionContinua::MIN_MUESTRAS; $i++) {
            $this->revision($a, 'cpnu', '2026-11-26 09:00', 'sin_cambios', 5000, 'ligera');
            $this->revision($a, 'portal', '2026-11-26 09:00', 'ok', 2000); // el portal va aparte: no cuenta
        }
        // Errores y revisiones de hace más de 24 h no cuentan.
        $this->revision($a, 'cpnu', '2026-11-26 09:00', 'error', 900000, 'ligera');
        $this->revision($a, 'cpnu', '2026-11-24 09:00', 'ok', 900000, 'ligera');

        // (30 000 + 20 × 5 000) / 21 ≈ 6 190 ms.
        $this->assertEqualsWithDelta(6.190, ConfirmacionContinua::segundosPorCaso(), 0.01);
    }

    public function test_el_valor_por_defecto_es_6_segundos(): void
    {
        $this->assertSame(6.0, (float) (require config_path('fuentes.php'))['confirmacion']['segundos_por_caso']);
        $this->assertArrayNotHasKey('cada_dias', (require config_path('fuentes.php'))['confirmacion']);
    }

    public function test_cobertura_de_las_ultimas_24_horas(): void
    {
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        [$a, $b, $c, $d] = $this->casos(4);
        $this->revision($a, 'cpnu', '2026-11-26 07:00', 'sin_cambios');
        $this->revision($b, 'cpnu', '2026-11-25 11:00', 'ok');
        $this->revision($c, 'cpnu', '2026-11-25 10:00', 'ok'); // hace más de 24 h
        $this->revision($d, 'cpnu', '2026-11-26 09:00', 'error');
        $this->revision($d, 'portal', '2026-11-26 09:00', 'ok'); // el portal no cuenta

        $this->assertSame(['casos' => 4, 'revisados' => 2, 'porcentaje' => 50.0, 'deficit' => 2], ConfirmacionContinua::cobertura24h());
    }

    public function test_el_comando_imprime_conteos(): void
    {
        Carbon::setTestNow($this->bogota('2026-11-26 10:30'));
        $this->casos(2);

        $this->artisan('procesalia:confirmar-casos')
            ->expectsOutputToContain('Casos activos: 2')
            ->expectsOutputToContain('Casos encolados: 1')
            ->assertSuccessful();
    }
}
