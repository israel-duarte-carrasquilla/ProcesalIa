<?php

namespace Tests\Feature;

use App\Enums\Rol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class VisibilidadCasosTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    private const RADS = ['05001310300120240000100', '05001310300120240000500', '05001310300120240000600'];

    private function escenario(): array
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $segs = array_map(fn ($r) => $this->seguir($org, $admin, $r), self::RADS);

        return [$org, $admin, $segs];
    }

    public function test_abogado_solo_ve_asignados(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $segs[0]->asignados()->attach($abogado->id);

        $this->actingAs($abogado)->get('/casos')->assertOk()
            ->assertViewHas('seguimientos', fn ($p) => $p->count() === 1 && $p->first()->id === $segs[0]->id);
        $this->actingAs($abogado)->get('/casos/'.$segs[0]->id)->assertOk();
        $this->actingAs($abogado)->get('/casos/'.$segs[1]->id)->assertNotFound();
    }

    public function test_asistente_solo_ve_asignados(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $asistente = $this->usuarioDe($org, Rol::Asistente);
        $segs[2]->asignados()->attach($asistente->id);

        $this->actingAs($asistente)->get('/casos')->assertOk()
            ->assertViewHas('seguimientos', fn ($p) => $p->count() === 1);
        $this->actingAs($asistente)->get('/casos/'.$segs[0]->id)->assertNotFound();
    }

    public function test_admin_y_analista_ven_todos(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $analista = $this->usuarioDe($org, Rol::Analista);

        foreach ([$admin, $analista] as $u) {
            $this->actingAs($u)->get('/casos')->assertOk()
                ->assertViewHas('seguimientos', fn ($p) => $p->count() === 3);
            $this->actingAs($u)->get('/casos/'.$segs[1]->id)->assertOk();
        }
    }

    public function test_finanzas_no_ve_casos(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $fin = $this->usuarioDe($org, Rol::Finanzas);
        $segs[0]->asignados()->attach($fin->id);

        $this->actingAs($fin)->get('/casos')->assertForbidden();
        $this->actingAs($fin)->get('/casos/'.$segs[0]->id)->assertNotFound();
    }

    public function test_asistente_no_puede_crear(): void
    {
        [$org] = $this->escenario();
        $asistente = $this->usuarioDe($org, Rol::Asistente);

        $this->actingAs($asistente)->get('/casos/create')->assertForbidden();
        $this->actingAs($asistente)->post('/casos', ['radicado' => '05001310300120240000700'])->assertForbidden();
    }

    public function test_solo_admin_asigna(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $segs[0]->asignados()->attach($abogado->id);
        $otro = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($abogado)->post('/casos/'.$segs[0]->id.'/asignaciones', ['user_id' => $otro->id])->assertForbidden();
        $this->actingAs($admin)->post('/casos/'.$segs[0]->id.'/asignaciones', ['user_id' => $otro->id])->assertRedirect();
        $this->assertDatabaseHas('asignaciones', ['seguimiento_id' => $segs[0]->id, 'user_id' => $otro->id]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'caso.asignado', 'entidad_id' => $segs[0]->id]);
    }

    public function test_no_se_asigna_usuario_de_otra_organizacion(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $otraOrg = $this->organizacionActiva('Otra');
        $ajeno = $this->usuarioDe($otraOrg, Rol::Abogado);

        $this->actingAs($admin)->post('/casos/'.$segs[0]->id.'/asignaciones', ['user_id' => $ajeno->id])
            ->assertSessionHasErrors('user_id');
        $this->assertDatabaseMissing('asignaciones', ['user_id' => $ajeno->id]);
    }

    public function test_no_se_asigna_usuario_cuyo_rol_no_ve_casos(): void
    {
        [$org, $admin, $segs] = $this->escenario();
        $fin = $this->usuarioDe($org, Rol::Finanzas);

        $this->actingAs($admin)->post('/casos/'.$segs[0]->id.'/asignaciones', ['user_id' => $fin->id])
            ->assertSessionHasErrors('user_id');
        $this->assertDatabaseMissing('asignaciones', ['user_id' => $fin->id]);
    }
}
