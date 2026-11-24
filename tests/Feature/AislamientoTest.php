<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\Caso;
use App\Models\Seguimiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class AislamientoTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    private const RAD = '05001310300120240000100';

    public function test_usuario_no_ve_seguimiento_de_otra_organizacion_por_url(): void
    {
        $a = $this->organizacionActiva('A');
        $b = $this->organizacionActiva('B');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);
        $adminB = $this->usuarioDe($b, Rol::AdminOrganizacion);
        $segB = $this->seguir($b, $adminB, self::RAD);

        $this->actingAs($adminA)->get('/casos/'.$segB->id)->assertNotFound();
        $this->actingAs($adminA)->post('/casos/'.$segB->id.'/asignaciones', ['user_id' => $adminA->id])->assertNotFound();
    }

    public function test_listado_solo_trae_casos_de_mi_organizacion(): void
    {
        $a = $this->organizacionActiva('A');
        $b = $this->organizacionActiva('B');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);
        $adminB = $this->usuarioDe($b, Rol::AdminOrganizacion);
        $this->seguir($a, $adminA, self::RAD);
        $this->seguir($b, $adminB, self::RAD);

        $this->assertSame(1, Caso::count());

        $this->actingAs($adminA)->get('/casos')->assertOk()
            ->assertViewHas('seguimientos', fn ($p) => $p->count() === 1 && $p->first()->organizacion_id === $a->id);
        $this->actingAs($adminB)->get('/casos')->assertOk()
            ->assertViewHas('seguimientos', fn ($p) => $p->count() === 1 && $p->first()->organizacion_id === $b->id);
    }

    public function test_superadmin_no_ve_casos_de_organizaciones(): void
    {
        $a = $this->organizacionActiva('A');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);
        $this->seguir($a, $adminA, self::RAD);

        $super = User::factory()->create();
        $super->forceFill(['organizacion_id' => null, 'rol' => Rol::Superadmin])->save();

        $r = $this->actingAs($super)->get('/casos');
        $r->assertForbidden();
        $r->assertDontSee(self::RAD);
    }

    public function test_sin_usuario_autenticado_el_scope_devuelve_vacio(): void
    {
        $a = $this->organizacionActiva('A');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);
        $this->seguir($a, $adminA, self::RAD);

        $this->assertSame(0, Seguimiento::count());
        $this->assertSame(1, Seguimiento::sinAislamiento()->count());
    }
}
