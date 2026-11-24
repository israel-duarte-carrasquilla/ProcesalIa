<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class NavegacionTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    private function enlace(string $ruta): string
    {
        return 'href="'.route($ruta).'"';
    }

    public function test_abogado_ve_casos_y_no_organizaciones(): void
    {
        $org = $this->organizacionActiva('Bufete Uno');
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($abogado)->get('/dashboard')->assertOk()
            ->assertSee($this->enlace('casos.index'), false)
            ->assertSee('Bufete Uno')
            ->assertDontSee($this->enlace('plataforma.organizaciones.index'), false)
            ->assertDontSee($this->enlace('importacion.create'), false);
    }

    public function test_admin_organizacion_ve_importar_casos(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->get('/dashboard')->assertOk()
            ->assertSee($this->enlace('casos.index'), false)
            ->assertSee($this->enlace('importacion.create'), false)
            ->assertSee('Importar casos');
    }

    public function test_superadmin_ve_organizaciones_y_no_casos(): void
    {
        $super = User::factory()->create();
        $super->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        $this->actingAs($super)->get('/dashboard')->assertOk()
            ->assertSee($this->enlace('plataforma.organizaciones.index'), false)
            ->assertDontSee($this->enlace('casos.index'), false)
            ->assertDontSee($this->enlace('importacion.create'), false);
    }

    public function test_finanzas_no_ve_casos_ni_importar(): void
    {
        $org = $this->organizacionActiva();
        $finanzas = $this->usuarioDe($org, Rol::Finanzas);

        $this->actingAs($finanzas)->get('/dashboard')->assertOk()
            ->assertDontSee($this->enlace('casos.index'), false)
            ->assertDontSee($this->enlace('importacion.create'), false)
            ->assertDontSee($this->enlace('plataforma.organizaciones.index'), false);
    }
}
