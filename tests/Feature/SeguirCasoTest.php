<?php

namespace Tests\Feature;

use App\Dominio\Radicado;
use App\Enums\Rol;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Seguimiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class SeguirCasoTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    public function test_dos_terminaciones_son_un_caso_con_dos_radicados(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $s1 = $this->seguir($org, $admin, '05001310300120240000100');
        $s2 = $this->seguir($org, $admin, '05001310300120240000103');

        $this->assertSame($s1->id, $s2->id);
        $this->assertSame(1, Caso::count());
        $this->assertSame('050013103001202400001', Caso::first()->radicado_base);
        $this->assertSame(1, Seguimiento::sinAislamiento()->count());
        $this->assertSame(2, DB::table('seguimiento_radicados')->count());
    }

    public function test_seguir_dos_veces_es_idempotente(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->seguir($org, $admin, '05001310300120240000100');
        $this->seguir($org, $admin, '05001310300120240000100');

        $this->assertSame(1, Seguimiento::sinAislamiento()->count());
        $this->assertSame(1, DB::table('seguimiento_radicados')->count());
    }

    public function test_reactiva_seguimiento_terminado(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $s = $this->seguir($org, $admin, '05001310300120240000100');
        $s->forceFill(['activo_hasta' => '2026-01-01'])->save();

        $this->seguir($org, $admin, '05001310300120240000100');

        $this->assertNull(Seguimiento::sinAislamiento()->find($s->id)->activo_hasta);
        $this->assertSame(1, Seguimiento::sinAislamiento()->count());
    }

    public function test_abogado_que_agrega_queda_asignado(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $s = $this->seguir($org, $abogado, '05001310300120240000100');

        $this->assertDatabaseHas('asignaciones', ['seguimiento_id' => $s->id, 'user_id' => $abogado->id]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'caso.seguido', 'entidad_id' => $s->id]);
    }

    public function test_admin_que_agrega_no_queda_asignado_pero_si_los_indicados(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $s = $this->seguir($org, $admin, '05001310300120240000100', [$abogado->id]);

        $this->assertSame([$abogado->id], DB::table('asignaciones')->where('seguimiento_id', $s->id)->pluck('user_id')->all());
    }

    public function test_asignar_a_usuario_de_otra_organizacion_falla(): void
    {
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);

        try {
            $this->seguir($org, $admin, '05001310300120240000100', [$ajeno->id]);
            $this->fail('Debió lanzar excepción');
        } catch (InvalidArgumentException) {
        }
        $this->assertSame(0, Seguimiento::sinAislamiento()->count());
        $this->assertSame(0, Caso::count());
    }

    public function test_radicado_invalido_muestra_error(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->post('/casos', ['radicado' => '0500131030012024000010'])
            ->assertSessionHasErrors(['radicado' => 'El radicado debe tener 23 dígitos y tiene 22.']);
        $this->assertSame(0, Caso::count());
    }

    public function test_crear_por_http_redirige_al_detalle(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->post('/casos', ['radicado' => '05001310300120240000100', 'alias' => 'Pérez'])
            ->assertRedirect();
        $this->assertSame('Pérez', Seguimiento::sinAislamiento()->first()->alias);
    }

    public function test_instancias_solo_de_radicados_seguidos_por_la_organizacion(): void
    {
        $a = $this->organizacionActiva('A');
        $b = $this->organizacionActiva('B');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);
        $adminB = $this->usuarioDe($b, Rol::AdminOrganizacion);
        $sa = $this->seguir($a, $adminA, '05001310300120240000100');
        $this->seguir($b, $adminB, '05001310300120240000103');
        foreach (['05001310300120240000100', '05001310300120240000103'] as $r) {
            Instancia::create(['caso_id' => $sa->caso_id, 'radicado' => $r, 'cod_despacho' => substr($r, 0, 12)]);
        }

        $this->assertSame(['05001310300120240000100'], $sa->instancias()->pluck('radicado')->all());

        $this->actingAs($adminA)->get('/casos/'.$sa->id)->assertOk()
            ->assertSee('05001310300120240000100')->assertDontSee('05001310300120240000103');
    }

    public function test_seguimiento_preexistente_se_devuelve_sin_error(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $caso = Caso::create(['radicado_base' => '050013103001202400001']);
        $existente = new Seguimiento;
        $existente->forceFill(['organizacion_id' => $org->id, 'caso_id' => $caso->id, 'activo_desde' => '2026-01-01', 'creado_por' => $admin->id])->save();

        $s = $this->seguir($org, $admin, '05001310300120240000100');

        $this->assertSame($existente->id, $s->id);
        $this->assertSame(1, Seguimiento::sinAislamiento()->count());
    }

    public function test_usuario_de_otra_organizacion_no_puede_seguir(): void
    {
        $a = $this->organizacionActiva('A');
        $b = $this->organizacionActiva('B');
        $adminB = $this->usuarioDe($b, Rol::AdminOrganizacion);

        $this->expectException(InvalidArgumentException::class);
        $this->seguir($a, $adminB, '05001310300120240000100');
    }

    public function test_superadmin_puede_seguir_en_nombre_de_una_organizacion_sin_quedar_asignado(): void
    {
        $org = $this->organizacionActiva();
        $super = User::factory()->create();
        $super->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        $s = $this->seguir($org, $super, '05001310300120240000100');

        $this->assertSame($org->id, $s->organizacion_id);
        $this->assertSame(0, DB::table('asignaciones')->where('seguimiento_id', $s->id)->count());
    }

    public function test_clave_duplicada_concurrente_se_resuelve_con_el_existente(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $idConcurrente = null;

        Seguimiento::creating(function (Seguimiento $s) use (&$idConcurrente) {
            static $hecho = false;
            if ($hecho) {
                return;
            }
            $hecho = true;
            $idConcurrente = DB::table('seguimientos')->insertGetId([
                'organizacion_id' => $s->organizacion_id, 'caso_id' => $s->caso_id,
                'activo_desde' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $r = $this->seguir($org, $admin, '05001310300120240000100');

        $this->assertNotNull($idConcurrente);
        $this->assertSame($idConcurrente, $r->id);
        $this->assertSame(1, Seguimiento::sinAislamiento()->count());
        $this->assertSame(1, DB::table('seguimiento_radicados')->count());
    }
}
