<?php

namespace Tests\Feature\Usuarios;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class UsuariosPlataformaTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private function plataforma(Rol $rol = Rol::Superadmin): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => $rol])->save();

        return $u->refresh();
    }

    public function test_invita_primer_admin_a_organizacion_sin_usuarios(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $super = $this->plataforma();

        $this->actingAs($super)->get("/plataforma/organizaciones/{$org->id}/usuarios")
            ->assertOk()->assertSee('Sin usuarios: invita al primer administrador');

        $this->actingAs($super)->post("/plataforma/organizaciones/{$org->id}/usuarios", ['name' => 'Primero', 'email' => 'primero@bufete.test', 'rol' => 'admin_organizacion'])
            ->assertRedirect("/plataforma/organizaciones/{$org->id}/usuarios");

        $u = User::where('email', 'primero@bufete.test')->firstOrFail();
        $this->assertSame($org->id, $u->organizacion_id);
        $this->assertSame(Rol::AdminOrganizacion, $u->rol);
        $this->actingAs($super)->get("/plataforma/organizaciones/{$org->id}/usuarios")->assertSee('Invitación pendiente');
    }

    public function test_invita_finanzas_plataforma(): void
    {
        Notification::fake();
        $super = $this->plataforma();

        $this->actingAs($super)->post('/plataforma/usuarios', ['name' => 'Fin', 'email' => 'fin@procesalia.test', 'rol' => 'finanzas_plataforma'])
            ->assertRedirect('/plataforma/usuarios');

        $u = User::where('email', 'fin@procesalia.test')->firstOrFail();
        $this->assertNull($u->organizacion_id);
        $this->assertSame(Rol::FinanzasPlataforma, $u->rol);
        $this->actingAs($super)->get('/plataforma/usuarios')->assertSee('fin@procesalia.test')->assertSee('Finanzas plataforma');
    }

    public function test_rol_de_plataforma_en_formulario_de_organizacion_es_invalido(): void
    {
        $org = $this->organizacionActiva();

        $this->actingAs($this->plataforma())->post("/plataforma/organizaciones/{$org->id}/usuarios", ['name' => 'X', 'email' => 'x@y.test', 'rol' => 'superadmin'])
            ->assertSessionHasErrors('rol');
        $this->assertDatabaseMissing('users', ['email' => 'x@y.test']);
    }

    public function test_rol_de_organizacion_en_formulario_de_plataforma_es_invalido(): void
    {
        $this->actingAs($this->plataforma())->post('/plataforma/usuarios', ['name' => 'X', 'email' => 'x@y.test', 'rol' => 'abogado'])
            ->assertSessionHasErrors('rol');
    }

    public function test_no_autorizados_reciben_403(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->get('/plataforma/usuarios')->assertForbidden();
        $this->actingAs($admin)->get("/plataforma/organizaciones/{$org->id}/usuarios")->assertForbidden();
        $fin = $this->plataforma(Rol::FinanzasPlataforma);
        $this->actingAs($fin)->get('/plataforma/usuarios')->assertForbidden();
        $this->actingAs($fin)->get("/plataforma/organizaciones/{$org->id}/usuarios")->assertForbidden();
        $this->actingAs($fin)->post('/plataforma/usuarios', ['name' => 'X', 'email' => 'x@y.test', 'rol' => 'superadmin'])->assertForbidden();
    }

    public function test_superadmin_no_puede_desactivarse_a_si_mismo(): void
    {
        $super = $this->plataforma();

        $this->actingAs($super)->from('/plataforma/usuarios')->post("/plataforma/usuarios/{$super->id}/desactivar")
            ->assertSessionHasErrors('usuario');
        $this->assertNull($super->refresh()->desactivado_at);
    }

    public function test_desactiva_reactiva_y_reenvia_usuario_de_organizacion(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $super = $this->plataforma();
        $a = $this->usuarioDe($org, Rol::Abogado);
        $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($super)->post("/plataforma/organizaciones/{$org->id}/usuarios/{$a->id}/desactivar")->assertRedirect();
        $this->assertNotNull($a->refresh()->desactivado_at);
        $this->actingAs($super)->post("/plataforma/organizaciones/{$org->id}/usuarios/{$a->id}/reactivar")->assertRedirect();
        $this->assertNull($a->refresh()->desactivado_at);

        $a->forceFill(['invitacion_aceptada_at' => null])->save();
        $this->actingAs($super)->post("/plataforma/organizaciones/{$org->id}/usuarios/{$a->id}/reenviar")->assertRedirect();
        $this->actingAs($super)->patch("/plataforma/organizaciones/{$org->id}/usuarios/{$a->id}/rol", ['rol' => 'asistente'])->assertRedirect();
        $this->assertSame(Rol::Asistente, $a->refresh()->rol);
    }

    public function test_usuario_de_otra_organizacion_en_url_es_404(): void
    {
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);
        $super = $this->plataforma();

        foreach (['desactivar', 'reactivar', 'reenviar'] as $accion) {
            $this->actingAs($super)->post("/plataforma/organizaciones/{$org->id}/usuarios/{$ajeno->id}/{$accion}")->assertNotFound();
        }
        $this->actingAs($super)->patch("/plataforma/organizaciones/{$org->id}/usuarios/{$ajeno->id}/rol", ['rol' => 'asistente'])->assertNotFound();
        $this->assertNull($ajeno->refresh()->desactivado_at);
    }

    public function test_usuario_de_organizacion_en_rutas_de_plataforma_es_404(): void
    {
        $ajeno = $this->usuarioDe($this->organizacionActiva(), Rol::Abogado);

        $this->actingAs($this->plataforma())->post("/plataforma/usuarios/{$ajeno->id}/desactivar")->assertNotFound();
    }

    public function test_invitar_en_organizacion_no_activa_muestra_error_sin_500(): void
    {
        $org = $this->organizacionActiva();
        $org->forceFill(['estado' => EstadoOrganizacion::Suspendida])->save();

        $this->actingAs($this->plataforma())->from("/plataforma/organizaciones/{$org->id}/usuarios")
            ->post("/plataforma/organizaciones/{$org->id}/usuarios", ['name' => 'X', 'email' => 'x@y.test', 'rol' => 'abogado'])
            ->assertSessionHasErrors(['organizacion' => 'La organización no está activa.']);
    }

    public function test_pagina_de_organizacion_no_muestra_casos(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->seguir($org, $admin, '11001310300120240012300');

        $this->actingAs($this->plataforma())->get("/plataforma/organizaciones/{$org->id}/usuarios")
            ->assertOk()->assertSee($admin->email)->assertDontSee('1100131030012024001');
    }

    public function test_indice_de_organizaciones_muestra_contador_y_enlace(): void
    {
        $org = $this->organizacionActiva();
        $this->usuarioDe($org, Rol::Abogado);
        $b = $this->usuarioDe($org, Rol::Abogado);
        $b->forceFill(['desactivado_at' => now()])->save();
        $vacia = $this->organizacionActiva('Vacía');

        $r = $this->actingAs($this->plataforma())->get('/plataforma/organizaciones');

        $r->assertOk()->assertSee('Usuarios activos: 1')->assertSee('Usuarios activos: 0')
            ->assertSee("/plataforma/organizaciones/{$org->id}/usuarios")
            ->assertSee('Sin usuarios: invita al primer administrador');
    }

    public function test_navegacion_del_superadmin_incluye_usuarios_de_plataforma(): void
    {
        $this->actingAs($this->plataforma())->get('/plataforma/organizaciones')->assertSee('Usuarios de plataforma');
    }
}
