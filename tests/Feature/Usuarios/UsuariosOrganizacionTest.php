<?php

namespace Tests\Feature\Usuarios;

use App\Acciones\CambiarRolUsuario;
use App\Enums\Rol;
use App\Models\Auditoria;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class UsuariosOrganizacionTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => Rol::Superadmin])->save();

        return $u->refresh();
    }

    public function test_admin_ve_solo_usuarios_de_su_organizacion(): void
    {
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $propio = $this->usuarioDe($org, Rol::Abogado);
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);
        $super = $this->superadmin();

        $r = $this->actingAs($admin)->get('/usuarios');

        $r->assertOk()->assertSee($propio->email)->assertDontSee($ajeno->email)->assertDontSee($super->email);
    }

    public function test_invita_con_rol_asistente_y_aparece_invitacion_pendiente(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->post('/usuarios', ['name' => 'Ana', 'email' => 'ana@bufete.test', 'rol' => 'asistente'])
            ->assertRedirect('/usuarios')
            ->assertSessionHas('status', 'Invitación enviada a ana@bufete.test.');

        $nuevo = User::where('email', 'ana@bufete.test')->firstOrFail();
        $this->assertSame(Rol::Asistente, $nuevo->rol);
        $this->assertSame($org->id, $nuevo->organizacion_id);
        $this->actingAs($admin)->get('/usuarios')->assertSee('Invitación pendiente');
    }

    public function test_rol_de_plataforma_o_invalido_da_error_de_validacion(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->post('/usuarios', ['name' => 'X', 'email' => 'x@bufete.test', 'rol' => 'superadmin'])
            ->assertSessionHasErrors('rol');
        $this->assertNull(User::where('email', 'x@bufete.test')->first());
    }

    public function test_correo_repetido_da_error_sin_500(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->post('/usuarios', ['name' => 'X', 'email' => $admin->email, 'rol' => 'abogado'])
            ->assertSessionHasErrors('email');
    }

    public function test_aviso_cuando_el_correo_no_se_pudo_enviar(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp'));
        \Illuminate\Support\Facades\Password::shouldReceive('broker')->andThrow(new \RuntimeException('smtp'));

        $this->actingAs($admin)->post('/usuarios', ['name' => 'Ana', 'email' => 'ana@bufete.test', 'rol' => 'abogado'])
            ->assertSessionHas('status', 'Usuario creado, pero el correo no se pudo enviar. Usa «Reenviar invitación».');
    }

    public function test_cambiar_rol_de_usuario_de_otra_organizacion_da_404(): void
    {
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);

        $this->actingAs($admin)->patch("/usuarios/{$ajeno->id}/rol", ['rol' => 'asistente'])->assertNotFound();
        $this->actingAs($admin)->post("/usuarios/{$ajeno->id}/desactivar")->assertNotFound();
        $this->assertSame(Rol::Abogado, $ajeno->refresh()->rol);
        $this->assertTrue($ajeno->estaActivo());
    }

    public function test_usuario_de_plataforma_da_404(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $super = $this->superadmin();

        $this->actingAs($admin)->post("/usuarios/{$super->id}/desactivar")->assertNotFound();
    }

    public function test_abogado_recibe_403_en_todas_las_rutas(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $otro = $this->usuarioDe($org, Rol::Asistente);

        $this->actingAs($abogado);
        $this->get('/usuarios')->assertForbidden();
        $this->get('/usuarios/invitar')->assertForbidden();
        $this->post('/usuarios', ['name' => 'X', 'email' => 'x@y.test', 'rol' => 'abogado'])->assertForbidden();
        $this->patch("/usuarios/{$otro->id}/rol", ['rol' => 'abogado'])->assertForbidden();
        $this->post("/usuarios/{$otro->id}/desactivar")->assertForbidden();
        $this->post("/usuarios/{$otro->id}/reactivar")->assertForbidden();
        $this->post("/usuarios/{$otro->id}/reenviar")->assertForbidden();
    }

    public function test_cambia_rol_y_audita(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($admin)->patch("/usuarios/{$u->id}/rol", ['rol' => 'analista'])->assertRedirect('/usuarios');

        $this->assertSame(Rol::Analista, $u->refresh()->rol);
        $a = Auditoria::where('accion', 'usuario.rol_cambiado')->where('entidad_id', $u->id)->firstOrFail();
        $this->assertSame('abogado', $a->antes['rol']);
        $this->assertSame('analista', $a->despues['rol']);
    }

    public function test_rol_de_plataforma_por_patch_da_error_de_validacion(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($admin)->patch("/usuarios/{$u->id}/rol", ['rol' => 'superadmin'])->assertSessionHasErrors('rol');
        $this->assertSame(Rol::Abogado, $u->refresh()->rol);
    }

    public function test_degradarse_siendo_ultimo_admin_da_error_no_500(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->from('/usuarios')->patch("/usuarios/{$admin->id}/rol", ['rol' => 'abogado'])
            ->assertRedirect('/usuarios')
            ->assertSessionHasErrors(['usuario' => 'No puedes quitar el rol al último administrador activo.']);
        $this->assertSame(Rol::AdminOrganizacion, $admin->refresh()->rol);
    }

    public function test_con_dos_admins_uno_puede_degradarse(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->usuarioDe($org, Rol::AdminOrganizacion);

        app(CambiarRolUsuario::class)->ejecutar($admin, $admin, Rol::Abogado);

        $this->assertSame(Rol::Abogado, $admin->refresh()->rol);
    }

    public function test_mismo_rol_no_audita(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);

        app(CambiarRolUsuario::class)->ejecutar($u, $admin, Rol::Abogado);

        $this->assertSame(0, Auditoria::where('accion', 'usuario.rol_cambiado')->count());
    }

    public function test_accion_rechaza_rol_de_plataforma_y_objetivo_de_plataforma_y_otra_org(): void
    {
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);
        $super = $this->superadmin();
        $accion = app(CambiarRolUsuario::class);

        try {
            $accion->ejecutar($u, $admin, Rol::Superadmin);
            $this->fail('Debió fallar la validación.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rol', $e->errors());
        }
        foreach ([$ajeno, $super] as $objetivo) {
            try {
                $accion->ejecutar($objetivo, $admin, Rol::Abogado);
                $this->fail('Debió fallar la autorización.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }
        // Un admin desactivado ya no puede actuar.
        $admin->forceFill(['desactivado_at' => now()])->save();
        $this->expectException(AuthorizationException::class);
        $accion->ejecutar($u, $admin, Rol::Analista);
    }

    public function test_superadmin_puede_cambiar_rol_de_usuario_de_organizacion(): void
    {
        $org = $this->organizacionActiva();
        $u = $this->usuarioDe($org, Rol::Abogado);

        app(CambiarRolUsuario::class)->ejecutar($u, $this->superadmin(), Rol::Finanzas);

        $this->assertSame(Rol::Finanzas, $u->refresh()->rol);
    }

    public function test_desactivar_y_reactivar_desde_la_interfaz_audita(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($admin)->post("/usuarios/{$u->id}/desactivar")->assertRedirect('/usuarios');
        $this->assertFalse($u->refresh()->estaActivo());
        $this->assertSame(1, Auditoria::where('accion', 'usuario.desactivado')->where('entidad_id', $u->id)->count());
        $this->actingAs($admin)->get('/usuarios')->assertSee('Desactivado');

        $this->actingAs($admin)->post("/usuarios/{$u->id}/reactivar")->assertRedirect('/usuarios');
        $this->assertTrue($u->refresh()->estaActivo());
        $this->assertSame(1, Auditoria::where('accion', 'usuario.reactivado')->where('entidad_id', $u->id)->count());
    }

    public function test_desactivarse_a_si_mismo_da_error_no_500(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->actingAs($admin)->from('/usuarios')->post("/usuarios/{$admin->id}/desactivar")
            ->assertSessionHasErrors('usuario');
        $this->assertTrue($admin->refresh()->estaActivo());
    }

    public function test_reenviar_invitacion_pendiente_y_error_si_ya_acepto(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);

        $u->forceFill(['invitacion_aceptada_at' => now()])->save();
        $this->actingAs($admin)->from('/usuarios')->post("/usuarios/{$u->id}/reenviar")->assertSessionHasErrors('usuario');

        $u->forceFill(['invitacion_aceptada_at' => null])->save();
        $this->actingAs($admin)->post("/usuarios/{$u->id}/reenviar")
            ->assertRedirect('/usuarios')->assertSessionHas('status', 'Invitación reenviada.');
        Notification::assertSentTo($u, \App\Notifications\InvitacionUsuario::class);
    }

    public function test_enlace_usuarios_solo_visible_para_admin(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($admin)->get('/dashboard')->assertSee(route('usuarios.index'));
        $this->actingAs($abogado)->get('/dashboard')->assertDontSee(route('usuarios.index'));
    }

    public static function rutasConUsuario(): array
    {
        return [
            'rol' => ['patch', 'rol', ['rol' => 'asistente']],
            'desactivar' => ['post', 'desactivar', []],
            'reactivar' => ['post', 'reactivar', []],
            'reenviar' => ['post', 'reenviar', []],
        ];
    }

    /** @dataProvider rutasConUsuario */
    #[\PHPUnit\Framework\Attributes\DataProvider('rutasConUsuario')]
    public function test_usuario_de_otra_organizacion_o_de_plataforma_da_404_en_todas_las_rutas(string $metodo, string $ruta, array $datos): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);
        $ajeno->forceFill(['invitacion_aceptada_at' => null])->save();
        $super = $this->superadmin();

        foreach ([$ajeno, $super] as $objetivo) {
            $rolAntes = $objetivo->rol;
            $this->actingAs($admin)->{$metodo}("/usuarios/{$objetivo->id}/{$ruta}", $datos)->assertNotFound();
            $objetivo->refresh();
            $this->assertSame($rolAntes, $objetivo->rol);
            $this->assertNull($objetivo->desactivado_at);
        }
        Notification::assertNothingSent();
        $this->assertSame(0, Auditoria::where('accion', 'like', 'usuario.%')->count());
    }

    public function test_invitar_con_roles_de_plataforma_se_rechaza(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        foreach (['superadmin', 'finanzas_plataforma'] as $rol) {
            $this->actingAs($admin)->post('/usuarios', ['name' => 'X', 'email' => "$rol@bufete.test", 'rol' => $rol])
                ->assertSessionHasErrors('rol');
            $this->assertNull(User::where('email', "$rol@bufete.test")->first());
        }
    }

    public function test_usuario_sin_rol_muestra_marcador_en_el_listado(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $u->id)->update(['rol' => null]);

        $this->actingAs($admin)->get('/usuarios')->assertOk()->assertSee('— Sin rol —', false);
    }
}
