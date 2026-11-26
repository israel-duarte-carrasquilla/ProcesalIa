<?php

namespace Tests\Feature\Casos;

use App\Enums\Rol;
use App\Models\Caso;
use App\Models\CatalogoDespacho;
use App\Models\Seguimiento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Registro uno a uno con el juzgado actual confirmado (Plan 2c, Task 9). Datos sintéticos. */
class RegistroJuzgadoConfirmadoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const RADICADO = '05001310300120240012300';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-26 10:00', 'America/Bogota')->utc());
        $this->despacho('050013103001', 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLÍN');
        $this->despacho('050014003007', 'JUZGADO 007 CIVIL MUNICIPAL DE MEDELLÍN');
        $this->despacho('050014003099', 'JUZGADO 099 CIVIL MUNICIPAL DE MEDELLÍN', ['activo' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function despacho(string $codigo, string $nombre, array $datos = []): void
    {
        CatalogoDespacho::create(['codigo' => $codigo, 'nombre' => $nombre, 'fuente' => 'portal', 'activo' => true,
            ...CatalogoDespacho::columnasDeCodigo($codigo), ...$datos]);
    }

    private function admin()
    {
        return $this->usuarioDe($this->organizacionActiva(), Rol::AdminOrganizacion);
    }

    public function test_guarda_el_juzgado_confirmado(): void
    {
        $this->actingAs($this->admin())->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => '050014003007'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $s = Seguimiento::sinAislamiento()->sole();
        $this->assertSame('050014003007', $s->cod_despacho_confirmado);
        $this->assertTrue($s->despacho_confirmado_at->equalTo(now()));
        $this->assertDatabaseHas('auditoria', ['accion' => 'caso.seguido', 'entidad_id' => $s->id]);
    }

    public function test_sin_confirmacion_el_caso_se_crea_igual(): void
    {
        $this->actingAs($this->admin())->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => ''])
            ->assertRedirect()->assertSessionHasNoErrors();

        $s = Seguimiento::sinAislamiento()->sole();
        $this->assertNull($s->cod_despacho_confirmado);
        $this->assertNull($s->despacho_confirmado_at);
    }

    public function test_codigo_que_no_existe_en_el_catalogo_se_rechaza(): void
    {
        $this->actingAs($this->admin())->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => '050014003555'])
            ->assertSessionHasErrors(['cod_despacho_confirmado' => 'El juzgado elegido no está en el catálogo de despachos activos.']);
        $this->assertSame(0, Caso::count());
    }

    public function test_codigo_inactivo_se_rechaza(): void
    {
        $this->actingAs($this->admin())->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => '050014003099'])
            ->assertSessionHasErrors(['cod_despacho_confirmado' => 'El juzgado elegido no está en el catálogo de despachos activos.']);
        $this->assertSame(0, Caso::count());
    }

    public function test_codigo_mal_formado_se_rechaza(): void
    {
        $this->actingAs($this->admin())->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => '05001-4003'])
            ->assertSessionHasErrors(['cod_despacho_confirmado' => 'El código del juzgado debe tener exactamente 12 dígitos.']);
        $this->assertSame(0, Caso::count());
    }

    public function test_radicado_invalido_se_rechaza_con_la_regla_existente(): void
    {
        $this->actingAs($this->admin())->post('/casos', ['radicado' => '0500131030012024001230', 'cod_despacho_confirmado' => '050013103001'])
            ->assertSessionHasErrors(['radicado' => 'El radicado debe tener 23 dígitos y tiene 22.']);
        $this->assertSame(0, Caso::count());
    }

    public function test_volver_a_seguir_con_otro_juzgado_actualiza_la_confirmacion_y_sin_el_no_la_borra(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => '050013103001']);
        Carbon::setTestNow(now()->addHour());
        $this->actingAs($admin)->post('/casos', ['radicado' => self::RADICADO, 'cod_despacho_confirmado' => '050014003007']);
        $this->assertSame('050014003007', Seguimiento::sinAislamiento()->sole()->cod_despacho_confirmado);

        $this->actingAs($admin)->post('/casos', ['radicado' => self::RADICADO]);
        $this->assertSame('050014003007', Seguimiento::sinAislamiento()->sole()->cod_despacho_confirmado);
    }

    public function test_el_formulario_muestra_la_pregunta_del_juzgado(): void
    {
        $this->actingAs($this->admin())->get('/casos/create')
            ->assertOk()
            ->assertSee('Juzgado de radicación')
            ->assertSee('¿El proceso sigue en este juzgado?')
            ->assertSee('No, está en otro')
            ->assertSee('name="cod_despacho_confirmado"', false)
            ->assertSee('juzgados'.str_repeat('\\', 3).'/codigo'.str_repeat('\\', 3).'/__CODIGO__', false); // URL de la preselección (JSON escapado)
    }
}
