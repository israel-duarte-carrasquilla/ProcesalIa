<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\Revision;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\EstadosDelDia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Verificación de las 09:00 (Plan 2c, Task 5; requisito del dueño: todos los casos revisados
 * entre las 08:00 y las 09:00 de los días hábiles). Las corridas de estados de las 07, 08 y 09
 * cubren a cada caso por su juzgado; los que no tienen un juzgado utilizable van por radicado.
 * Datos sintéticos.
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
        Carbon::setTestNow($this->bogota('2026-11-26 06:00')); // seguidos antes de las 07:00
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

    private function resultado(DespachoPortal $d, string $r, string $dia = '2026-11-26'): void
    {
        EstadosDelDia::registrar($dia, (int) $d->id, $r);
    }

    private function sinDespacho(): int
    {
        return $this->seguir($this->org, $this->admin, self::SIN_DESPACHO)->caso_id;
    }

    private function verificar(): array
    {
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));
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
        $this->revision($c->caso_id, 'portal', '2026-11-26 07:30'); // sin formato: por radicado
        $this->revision($otro, 'cpnu', '2026-11-26 08:10', 'sin_cambios'); // sin despacho: por radicado
        $this->revision($fa->caso_id, 'cpnu', '2026-11-26 07:10', 'error'); // no hace falta: lo cubre el estado

        $res = $this->verificar();

        Log::shouldNotHaveReceived('critical');
        $this->assertSame('2026-11-26', $res['fecha']);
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

    public function test_un_caso_sin_revision_desde_las_7_deja_un_critical_solo_con_conteos(): void
    {
        Log::spy();
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $c = $this->instanciaSeguida(self::CIV1_A, self::CIV1);
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::FALLIDO);
        $this->resultado($this->despachoPortal(self::CIV1, self::PREF_CIV1), EstadosDelDia::SIN_ESTADO);
        $this->revision($fa->caso_id, 'portal', '2026-11-26 06:59'); // antes de las 07:00: no cuenta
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
        $this->assertNotNull($c);
    }

    public function test_juzgado_sin_prefijo_o_sin_corrida_hoy_no_cubre_a_sus_casos(): void
    {
        Log::spy();
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $c = $this->instanciaSeguida(self::CIV1_A, self::CIV1);
        $fam9 = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->resultado($fam9, EstadosDelDia::LEIDO, '2026-11-25'); // fue ayer: no cuenta hoy
        // CIV1 no tiene fila en el directorio: sin prefijo.

        $res = $this->verificar();

        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(2, $res['sin_revisar']);
        $this->assertSame(1, $res['juzgados'][BarridoMatutino::SIN_CONSULTAR]);
        $this->assertSame(1, $res['juzgados'][BarridoMatutino::SIN_PREFIJO]);
        Log::shouldHaveReceived('critical')->once();
        $this->assertNotNull($fa);
        $this->assertNotNull($c);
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

        $this->resultado($civ1, EstadosDelDia::SIN_ESTADO);
        $res = $this->verificar();
        $this->assertSame(1, $res['cubiertos_por_estado']);
        $this->assertSame(0, $res['sin_revisar']);
    }

    public function test_un_radicado_sin_despacho_del_caso_obliga_a_revisarlo_por_radicado(): void
    {
        $fa = $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->seguir($this->org, $this->admin, substr(self::FAM9_A, 0, 21).'02'); // aún sin instancia
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::LEIDO);

        $res = $this->verificar();

        $this->assertSame(0, $res['cubiertos_por_estado']);
        $this->assertSame(1, $res['sin_revisar']);
        $this->assertSame(1, Caso::count());
        $this->assertNotNull($fa);
    }

    public function test_no_cuenta_casos_activados_despues_de_las_7(): void
    {
        Log::spy();
        $this->sinDespacho();
        Carbon::setTestNow($this->bogota('2026-11-26 08:30'));
        $this->instanciaSeguida(self::FAM9_A, self::FAM9); // empezó a seguirse después de las 07:00
        $this->revision(Caso::orderBy('id')->first()->id, 'portal', '2026-11-26 07:05');

        $res = $this->verificar();

        Log::shouldNotHaveReceived('critical');
        $this->assertSame(1, $res['casos']);
        $this->assertTrue($res['a_tiempo']);
    }

    public function test_el_comando_imprime_conteos_sin_nombres(): void
    {
        $this->instanciaSeguida(self::FAM9_A, self::FAM9);
        $this->resultado($this->despachoPortal(self::FAM9, self::PREF_FAM9), EstadosDelDia::LEIDO);
        Carbon::setTestNow($this->bogota('2026-11-26 09:00'));

        $this->artisan('procesalia:verificar-barrido')
            ->expectsOutputToContain('Casos cubiertos: 1 de 1 (por estado: 1; por radicado: 0)')
            ->expectsOutputToContain('Juzgados: estado leído 1')
            ->doesntExpectOutputToContain('familia')
            ->assertSuccessful();
    }
}
