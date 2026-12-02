<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\IncidenteFuente;
use App\Models\Revision;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\EstadosDelDia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Verificación de las 09:50 (requisito del dueño: todos los casos revisados entre las 08:00 y las
 * 09:00 de los días hábiles; se verifica la ventana 08:00-09:50, que incluye la corrida de las
 * 09:00). Un caso está cubierto si el estado de TODOS sus juzgados se consultó con éxito en la
 * ventana (leído, o sin estado ese día), o si tuvo una revisión por radicado correcta en la ventana
 * en las DOS fuentes (o CPNU con el portal en incidente). Datos sintéticos.
 */
class BarridoMatutinoTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    private const CIV1 = 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN';

    private const PREF_CIV1 = 'juzgado de circuito - civil 001 medellin';

    private const FAM9_A = '08001311000920260012300';

    private const FAM9_B = '08001311000920260014500';

    private const CIV1_A = '05001310300120240000100';

    private const SIN_DESPACHO = '05001310300120240000900';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow($this->bogota('2026-11-26 07:00')); // seguidos antes de las 08:00
        $this->prepararEscenarioEstados();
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

    private function revision(int $casoId, string $fuente, string $bogota, string $resultado = 'ok'): void
    {
        Revision::create(['fuente' => $fuente, 'caso_id' => $casoId, 'inicio' => $this->bogota($bogota), 'resultado' => $resultado,
            'error_tipo' => $resultado === 'error' ? 'http' : null]);
    }

    /** Las dos fuentes bien: revisión por radicado completa. */
    private function porRadicado(int $casoId, string $bogota): void
    {
        $this->revision($casoId, 'cpnu', $bogota);
        $this->revision($casoId, 'portal', $bogota, 'sin_cambios');
    }

    /** Resultado del juzgado registrado por una corrida a esa hora (Bogotá). */
    private function resultado(DespachoPortal $d, string $r, string $bogota = '2026-11-26 08:05', string $dia = '2026-11-26'): void
    {
        $antes = now();
        Carbon::setTestNow($this->bogota($bogota));
        EstadosDelDia::registrar($dia, (int) $d->id, $r);
        Carbon::setTestNow($antes);
    }

    private function sinDespacho(): int
    {
        return $this->seguir($this->org, $this->admin, self::SIN_DESPACHO)->caso_id;
    }

    private function verificar(): array
    {
        Carbon::setTestNow($this->bogota('2026-11-26 09:50'));
        $this->artisan('procesalia:verificar-barrido')->assertSuccessful();

        return Cache::get(BarridoMatutino::CLAVE_RESULTADO);
    }

    public function test_casos_cubiertos_por_estado_y_por_radicado_sin_critical(): void
    {
        Log::spy();
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->instanciaSeguida(self::FAM9_B, self::FAM9);
        $c = $this->instanciaSeguida(self::CIV1_A, self::CIV1);
        $otro = $this->sinDespacho();
        $fam9 = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $civ1 = $this->despachoPortal(self::CIV1, self::PREF_CIV1);
        $this->resultado($fam9, EstadosDelDia::LEIDO);
        $this->resultado($civ1, EstadosDelDia::SIN_FORMATO);
        $this->porRadicado($c->caso_id, '2026-11-26 08:30'); // sin formato: por radicado
        $this->porRadicado($otro, '2026-11-26 09:40'); // sin despacho: por radicado (incluye la corrida de las 09:00)
        $this->revision($fa->caso_id, 'cpnu', '2026-11-26 08:10', 'error'); // no hace falta: lo cubre el estado

        $res = $this->verificar();

        Log::shouldNotHaveReceived('critical');
        $this->assertSame('2026-11-26', $res['fecha']);
        $this->assertSame('08:00', $res['ventana_desde']);
        $this->assertSame('09:50', $res['ventana_hasta']);
        $this->assertSame(4, $res['casos']);
        $this->assertSame(2, $res['cubiertos_por_estado']);
        $this->assertSame(2, $res['cubiertos_por_radicado']);
        $this->assertSame(0, $res['sin_revisar']);
        $this->assertTrue($res['a_tiempo']);
        $this->assertSame(1, $res['juzgados'][EstadosDelDia::LEIDO]);
        $this->assertSame(1, $res['juzgados'][EstadosDelDia::SIN_FORMATO]);
        $this->assertSame(0, $res['juzgados'][EstadosDelDia::FALLIDO]);
        $this->assertSame([(int) $fam9->id => EstadosDelDia::LEIDO, (int) $civ1->id => EstadosDelDia::SIN_FORMATO], $res['por_juzgado']);
    }

    public function test_por_radicado_exige_las_dos_fuentes_o_cpnu_con_el_portal_en_incidente(): void
    {
        $a = $this->sinDespacho();
        $this->revision($a, 'cpnu', '2026-11-26 08:20');
        $this->revision($a, 'portal', '2026-11-26 08:20', 'error');

        $this->assertSame(1, $this->verificar()['sin_revisar']);

        // El portal estuvo caído en la ventana (incidente abierto a las 08:15): basta CPNU.
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => $this->bogota('2026-11-26 08:15')]);
        $res = $this->verificar();
        $this->assertSame(0, $res['sin_revisar']);
        $this->assertSame(1, $res['cubiertos_por_radicado']);
    }

    public function test_por_radicado_acepta_el_cpnu_del_dia_antes_de_la_ventana(): void
    {
        // Fix C1: CPNU a lo sumo una vez al día por caso; la corrida de las 08:00 no lo repite.
        $a = $this->sinDespacho();
        $this->revision($a, 'cpnu', '2026-11-26 03:00');
        $this->revision($a, 'portal', '2026-11-26 08:20');

        $this->assertSame(1, $this->verificar()['cubiertos_por_radicado']);
    }

    public function test_un_incidente_del_portal_cerrado_antes_de_la_ventana_no_sirve(): void
    {
        $a = $this->sinDespacho();
        $this->revision($a, 'cpnu', '2026-11-26 08:20');
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => $this->bogota('2026-11-26 05:00'), 'fin_at' => $this->bogota('2026-11-26 07:30')]);

        $this->assertSame(1, $this->verificar()['sin_revisar']);
    }

    public function test_un_caso_sin_revision_en_la_ventana_deja_un_critical_solo_con_conteos(): void
    {
        Log::spy();
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->instanciaSeguida(self::CIV1_A, self::CIV1);
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::FALLIDO);
        $this->resultado($this->despachoPortal(self::CIV1, self::PREF_CIV1), EstadosDelDia::SIN_ESTADO);
        $this->porRadicado($fa->caso_id, '2026-11-26 07:59'); // antes de las 08:00: no cuenta
        $this->revision($fa->caso_id, 'cpnu', '2026-11-26 08:00', 'error'); // falla: no cuenta

        $res = $this->verificar();

        $this->assertSame(1, $res['sin_revisar']);
        $this->assertSame(1, $res['cubiertos_por_estado']);
        $this->assertFalse($res['a_tiempo']);
        Log::shouldHaveReceived('critical')->once()->withArgs(function ($msg, $ctx = []) {
            $todo = $msg.json_encode($ctx);

            return ($ctx['sin_revisar'] ?? null) === 1 && ($ctx['casos'] ?? null) === 2
                && ($ctx['juzgados'][EstadosDelDia::FALLIDO] ?? null) === 1
                && ! str_contains($todo, substr(self::FAM9_A, 0, 21)) && ! str_contains($todo, substr(self::CIV1_A, 0, 21))
                && ! str_contains($todo, 'familia') && ! str_contains($todo, 'FAMILIA');
        });
    }

    public function test_un_estado_leido_antes_de_las_8_no_cubre(): void
    {
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $fam9 = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->resultado($fam9, EstadosDelDia::LEIDO, '2026-11-26 07:05');

        $res = $this->verificar();

        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(1, $res['juzgados'][BarridoMatutino::SIN_CONSULTAR]);
        $this->assertSame(1, $res['sin_revisar']);
    }

    public function test_leido_en_la_ventana_sigue_cubriendo_aunque_una_corrida_posterior_falle(): void
    {
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $fam9 = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->resultado($fam9, EstadosDelDia::LEIDO, '2026-11-26 08:05');
        $this->resultado($fam9, EstadosDelDia::FALLIDO, '2026-11-26 09:03');

        $res = $this->verificar();

        $this->assertSame(1, $res['cubiertos_por_estado']);
        $this->assertSame(1, $res['juzgados'][EstadosDelDia::LEIDO]);
    }

    public function test_juzgado_sin_prefijo_o_de_otro_dia_no_cubre_a_sus_casos(): void
    {
        Log::spy();
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->instanciaSeguida(self::CIV1_A, self::CIV1);
        $fam9 = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->resultado($fam9, EstadosDelDia::LEIDO, '2026-11-26 08:05', '2026-11-25'); // la corrida era de otro día
        // CIV1 no tiene fila en el directorio: sin prefijo.

        $res = $this->verificar();

        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(2, $res['sin_revisar']);
        $this->assertSame(1, $res['juzgados'][BarridoMatutino::SIN_CONSULTAR]);
        $this->assertSame(1, $res['juzgados'][BarridoMatutino::SIN_PREFIJO]);
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_un_caso_con_instancias_en_dos_juzgados_necesita_que_los_dos_cubran(): void
    {
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        // Segunda instancia del mismo caso (otra terminación) en el juzgado civil.
        $this->instanciaDe($fa->caso_id, substr(self::FAM9_A, 0, 21).'01', self::CIV1);
        $this->seguir($this->org, $this->admin, substr(self::FAM9_A, 0, 21).'01');
        $fam9 = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $civ1 = $this->despachoPortal(self::CIV1, self::PREF_CIV1);
        $this->resultado($fam9, EstadosDelDia::LEIDO);
        $this->resultado($civ1, EstadosDelDia::PREFIJO_VIEJO);

        $res = $this->verificar();
        $this->assertSame(1, $res['casos']);
        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(1, $res['sin_revisar']);

        $this->resultado($civ1, EstadosDelDia::SIN_ESTADO, '2026-11-26 09:02');
        $res = $this->verificar();
        $this->assertSame(1, $res['cubiertos_por_estado']);
        $this->assertSame(0, $res['sin_revisar']);
    }

    public function test_un_radicado_sin_despacho_del_caso_obliga_a_revisarlo_por_radicado(): void
    {
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->seguir($this->org, $this->admin, substr(self::FAM9_A, 0, 21).'02'); // aún sin instancia
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::LEIDO);

        $res = $this->verificar();

        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(1, $res['sin_revisar']);
        $this->assertSame(1, Caso::count());
    }

    public function test_no_cuenta_casos_activados_despues_de_las_8(): void
    {
        Log::spy();
        $a = $this->sinDespacho();
        Carbon::setTestNow($this->bogota('2026-11-26 08:30'));
        $this->instanciaSeguida(self::FAM9_A, self::FAM9); // empezó a seguirse después de las 08:00
        $this->porRadicado($a, '2026-11-26 08:05');

        $res = $this->verificar();

        Log::shouldNotHaveReceived('critical');
        $this->assertSame(1, $res['casos']);
        $this->assertTrue($res['a_tiempo']);
    }

    public function test_el_comando_imprime_conteos_sin_nombres(): void
    {
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::LEIDO);
        Carbon::setTestNow($this->bogota('2026-11-26 09:50'));

        $this->artisan('procesalia:verificar-barrido')
            ->expectsOutputToContain('Casos cubiertos entre las 08:00 y las 09:50: 1 de 1 (por estado: 1; por radicado: 0)')
            ->expectsOutputToContain('Juzgados: estado leído 1')
            ->doesntExpectOutputToContain('familia')
            ->assertSuccessful();
    }

    public function test_sin_estado_con_el_portal_en_incidente_no_cubre(): void
    {
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::SIN_ESTADO);
        // Durante un incidente del portal, una búsqueda vacía no prueba que no hubo estado.
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => $this->bogota('2026-11-26 08:00'), 'fin_at' => $this->bogota('2026-11-26 08:40')]);

        $res = $this->verificar();
        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(1, $res['sin_revisar']);

        // Con revisión por radicado (CPNU; el portal estuvo en incidente) sí queda cubierto.
        $this->revision($fa->caso_id, 'cpnu', '2026-11-26 09:10');
        $this->assertSame(0, $this->verificar()['sin_revisar']);
    }

    public function test_leido_con_el_portal_en_incidente_sigue_cubriendo(): void
    {
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::LEIDO);
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => $this->bogota('2026-11-26 08:30')]);

        $this->assertSame(1, $this->verificar()['cubiertos_por_estado']);
    }
}
