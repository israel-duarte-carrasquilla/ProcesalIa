<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Importacion\ImportadorCasos;
use App\Jobs\CargaInicialCaso;
use App\Models\Caso;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\ResumenDiarioRecolector;
use App\Recoleccion\ResumenDiario;
use App\Recoleccion\TurnoCargaInicial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Disparo de la carga inicial (Plan 2c, Task 10): al registrar un caso sin historial (por el
 * formulario o la importación) se encola CargaInicialCaso en la cola prioritaria, una vez por
 * caso. Datos sintéticos.
 */
class CargaInicialDisparoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const RAD = '08001311000920260088800';

    private Organizacion $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        config(['fuentes.carga_inicial.activa' => true]);
        Queue::fake([CargaInicialCaso::class]);
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function casoId(string $radicado = self::RAD): int
    {
        return (int) Caso::where('radicado_base', substr($radicado, 0, 21))->value('id');
    }

    public function test_un_caso_nuevo_por_el_formulario_encola_la_carga_inicial_en_su_cola(): void
    {
        $this->actingAs($this->admin)->post('/casos', ['radicado' => self::RAD])->assertRedirect();

        Queue::assertPushedOn('carga_inicial', CargaInicialCaso::class, fn (CargaInicialCaso $j) => $j->casoId === $this->casoId()
            && $j->fase === CargaInicialCaso::FASE_COMPLETA);
        $this->assertTrue((bool) DB::table('cargas_iniciales')->where('caso_id', $this->casoId())->value('manual'));
        Queue::assertPushed(CargaInicialCaso::class, 1);
    }

    public function test_un_caso_que_ya_sigue_otra_organizacion_no_la_encola(): void
    {
        $otra = $this->organizacionActiva('Otra');
        $this->seguir($otra, $this->usuarioDe($otra, Rol::AdminOrganizacion), self::RAD);
        Queue::assertPushed(CargaInicialCaso::class, 1);

        $this->seguir($this->org, $this->admin, self::RAD);
        // Otra terminación del mismo caso, o volver a seguirlo: tampoco.
        $this->seguir($this->org, $this->admin, substr(self::RAD, 0, 21).'01');
        $this->seguir($otra, $this->usuarioDe($otra, Rol::AdminOrganizacion), self::RAD);

        Queue::assertPushed(CargaInicialCaso::class, 1);
    }

    public function test_un_caso_con_seguimiento_terminado_de_otra_organizacion_no_la_encola(): void
    {
        $otra = $this->organizacionActiva('Otra');
        $seg = $this->seguir($otra, $this->usuarioDe($otra, Rol::AdminOrganizacion), self::RAD);
        $seg->forceFill(['activo_hasta' => '2026-10-01'])->save();
        Queue::fake([CargaInicialCaso::class]);

        $this->seguir($this->org, $this->admin, self::RAD);

        Queue::assertNotPushed(CargaInicialCaso::class);
    }

    public function test_con_la_recoleccion_apagada_un_registro_manual_igual_corre(): void
    {
        config(['fuentes.recoleccion.activa' => false]);

        $this->seguir($this->org, $this->admin, self::RAD);

        Queue::assertPushed(CargaInicialCaso::class, 1);
    }

    public function test_con_la_recoleccion_apagada_la_importacion_queda_pendiente(): void
    {
        config(['fuentes.recoleccion.activa' => false]);

        app(ImportadorCasos::class)->importar($this->org, $this->admin, [['fila' => 1, 'radicado' => self::RAD]]);

        Queue::assertNotPushed(CargaInicialCaso::class);
        $this->assertSame(1, TurnoCargaInicial::pendientes());

        config(['fuentes.recoleccion.activa' => true]);
        $this->artisan('procesalia:carga-inicial')->assertSuccessful();
        Queue::assertPushed(CargaInicialCaso::class, 1);
    }

    public function test_el_interruptor_propio_la_apaga_y_el_caso_queda_pendiente(): void
    {
        config(['fuentes.carga_inicial.activa' => false]);

        $this->seguir($this->org, $this->admin, self::RAD);

        Queue::assertNotPushed(CargaInicialCaso::class);
        $this->assertSame(1, TurnoCargaInicial::pendientes());
    }

    public function test_no_se_duplica_por_caso(): void
    {
        $id = (int) $this->seguir($this->org, $this->admin, self::RAD)->caso_id;

        $this->assertSame([], CargaInicialCaso::solicitar([$id, $id]));
        Queue::assertPushed(CargaInicialCaso::class, 1);
        $this->assertSame(1, DB::table('cargas_iniciales')->count());
    }

    public function test_se_pausa_de_7_a_10_de_bogota(): void
    {
        Carbon::setTestNow('2026-11-26 12:00:00'); // 07:00 Bogotá
        $id = (int) $this->seguir($this->org, $this->admin, self::RAD)->caso_id;
        Queue::assertNotPushed(CargaInicialCaso::class);

        Carbon::setTestNow('2026-11-26 14:59:00'); // 09:59
        $this->assertNull(TurnoCargaInicial::siguiente());
        Carbon::setTestNow('2026-11-26 15:00:00'); // 10:00
        $this->assertSame($id, TurnoCargaInicial::siguiente());
        Queue::assertPushed(CargaInicialCaso::class, 1);
    }

    public function test_la_importacion_anota_en_bloque_sin_duplicados_y_encola_de_a_uno(): void
    {
        $otra = $this->organizacionActiva('Otra');
        $this->seguir($otra, $this->usuarioDe($otra, Rol::AdminOrganizacion), '08001311000920260099900');
        Queue::fake([CargaInicialCaso::class]);
        DB::table('cargas_iniciales')->update(['estado' => TurnoCargaInicial::HECHA]);
        $filas = [
            ['fila' => 1, 'radicado' => '08001311000920260011100'],
            ['fila' => 2, 'radicado' => '08001311000920260011101'], // mismo caso, otra terminación
            ['fila' => 3, 'radicado' => '08001311000920260022200'],
            ['fila' => 4, 'radicado' => '08001311000920260099900'], // ya lo sigue otra organización
            ['fila' => 5, 'radicado' => '08001311000920260033300'],
        ];

        $r = app(ImportadorCasos::class)->importar($this->org, $this->admin, $filas);

        $this->assertSame(5, $r->importadas());
        $esperados = [$this->casoId('08001311000920260011100'), $this->casoId('08001311000920260022200'), $this->casoId('08001311000920260033300')];
        $anotados = DB::table('cargas_iniciales')->where('manual', false)->orderBy('id')->pluck('caso_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame($esperados, $anotados);
        $this->assertSame(3, TurnoCargaInicial::pendientes());

        // Turno: uno a la vez; el siguiente sale solo cuando el anterior termina.
        Queue::assertPushed(CargaInicialCaso::class, 1);
        Queue::assertPushed(CargaInicialCaso::class, fn (CargaInicialCaso $j) => $j->casoId === $esperados[0]);
        $this->assertNull(TurnoCargaInicial::siguiente(), 'el turno está tomado');
        TurnoCargaInicial::terminar($esperados[0]);
        Queue::assertPushed(CargaInicialCaso::class, 2);
        Queue::assertPushed(CargaInicialCaso::class, fn (CargaInicialCaso $j) => $j->casoId === $esperados[1]);
        $this->assertSame(2, TurnoCargaInicial::pendientes());
    }

    public function test_un_registro_manual_pasa_antes_que_la_importacion(): void
    {
        $filas = [['fila' => 1, 'radicado' => '08001311000920260011100'], ['fila' => 2, 'radicado' => '08001311000920260022200']];
        app(ImportadorCasos::class)->importar($this->org, $this->admin, $filas);
        $manual = (int) $this->seguir($this->org, $this->admin, self::RAD)->caso_id;
        Queue::assertPushed(CargaInicialCaso::class, 1);

        TurnoCargaInicial::terminar($this->casoId('08001311000920260011100'));

        Queue::assertPushed(CargaInicialCaso::class, fn (CargaInicialCaso $j) => $j->casoId === $manual);
    }

    public function test_un_turno_estancado_se_retoma(): void
    {
        $id = (int) $this->seguir($this->org, $this->admin, self::RAD)->caso_id;
        DB::table('cargas_iniciales')->update(['fase' => 'estados', 'despues_de' => 42, 'en_curso_at' => now()->subMinutes(TurnoCargaInicial::ESTANCADO_MIN + 1)]);

        $this->artisan('procesalia:carga-inicial')->assertSuccessful();

        Queue::assertPushed(CargaInicialCaso::class, fn (CargaInicialCaso $j) => $j->casoId === $id && $j->fase === 'estados' && $j->despuesDe === 42);
    }

    public function test_el_atraso_se_ve_en_el_recolector_y_en_el_resumen_diario(): void
    {
        config(['fuentes.recoleccion.activa' => false]);
        app(ImportadorCasos::class)->importar($this->org, $this->admin, [
            ['fila' => 1, 'radicado' => '08001311000920260011100'], ['fila' => 2, 'radicado' => '08001311000920260022200'],
        ]);
        $superadmin = User::factory()->create();
        $superadmin->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();
        $superadmin->refresh();

        $this->actingAs($superadmin)->get('/plataforma/recolector')->assertOk()
            ->assertSee('Casos con la carga inicial (historial) pendiente: <strong>2</strong>', false);
        $datos = app(ResumenDiario::class)->datos('2026-11-26');
        $this->assertSame(2, $datos['carga_inicial_pendientes']);
        $lineas = implode(' ', (new ResumenDiarioRecolector('2026-11-26', $datos))->toMail($superadmin)->introLines);
        $this->assertStringContainsString('carga inicial (historial) pendiente: 2', $lineas);
    }
}
