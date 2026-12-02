<?php

namespace Tests\Feature\Usuarios;

use App\Acciones\DesactivarUsuario;
use App\Acciones\ReactivarUsuario;
use App\Enums\Rol;
use App\Models\Auditoria;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class DesactivacionTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => Rol::Superadmin])->save();

        return $u->refresh();
    }

    public function test_admin_desactiva_a_un_abogado_de_su_organizacion_y_se_audita(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        app(DesactivarUsuario::class)->ejecutar($abogado, $admin);

        $abogado->refresh();
        $this->assertNotNull($abogado->desactivado_at);
        $this->assertFalse($abogado->estaActivo());
        $this->assertSame(1, Auditoria::where('accion', 'usuario.desactivado')->where('entidad_id', $abogado->id)->count());
        $this->assertFalse(User::activos()->whereKey($abogado->id)->exists());
    }

    public function test_al_desactivar_se_borran_sesiones_y_rota_el_remember_token(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $antes = $abogado->remember_token;

        if (config('session.driver') === 'database') {
            \DB::table('sessions')->insert(['id' => 'x', 'user_id' => $abogado->id, 'payload' => '', 'last_activity' => time()]);
        }

        app(DesactivarUsuario::class)->ejecutar($abogado, $admin);

        $this->assertNotSame($antes, $abogado->refresh()->remember_token);
        if (config('session.driver') === 'database') {
            $this->assertSame(0, \DB::table('sessions')->where('user_id', $abogado->id)->count());
        }
    }

    public function test_no_puede_desactivarse_a_si_mismo(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->expectException(DomainException::class);
        app(DesactivarUsuario::class)->ejecutar($admin, $admin);
    }

    public function test_no_puede_desactivar_al_ultimo_admin_activo(): void
    {
        $org = $this->organizacionActiva();
        $unico = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $super = $this->superadmin();
        $this->usuarioDe($org, Rol::AdminOrganizacion)->forceFill(['desactivado_at' => now()])->save();

        try {
            app(DesactivarUsuario::class)->ejecutar($unico, $super);
            $this->fail('Debió lanzar DomainException');
        } catch (DomainException $e) {
            $this->assertStringContainsString('último administrador', $e->getMessage());
        }
        $this->assertNull($unico->refresh()->desactivado_at);
    }

    public function test_si_hay_otro_admin_activo_si_se_puede(): void
    {
        $org = $this->organizacionActiva();
        $a = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $b = $this->usuarioDe($org, Rol::AdminOrganizacion);

        app(DesactivarUsuario::class)->ejecutar($a, $b);

        $this->assertNotNull($a->refresh()->desactivado_at);
    }

    public function test_un_actor_desactivado_no_puede_actuar(): void
    {
        $objetivo = $this->superadmin();
        $actor = $this->superadmin();
        // Desactivado en otra petición: la instancia en memoria quedó obsoleta.
        \DB::table('users')->where('id', $actor->id)->update(['desactivado_at' => now()]);

        $this->expectException(AuthorizationException::class);
        app(DesactivarUsuario::class)->ejecutar($objetivo, $actor);
    }

    public function test_actor_desactivado_no_puede_reactivar(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $otro = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $abogado->forceFill(['desactivado_at' => now()])->save();
        \DB::table('users')->where('id', $admin->id)->update(['desactivado_at' => now()]);

        $this->expectException(AuthorizationException::class);
        app(ReactivarUsuario::class)->ejecutar($abogado, $admin);
    }

    public function test_desactivar_a_un_desactivado_no_cambia_nada(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $abogado->forceFill(['desactivado_at' => '2026-01-01 10:00:00'])->save();
        $token = $abogado->refresh()->remember_token;

        app(DesactivarUsuario::class)->ejecutar($abogado, $admin);

        $abogado->refresh();
        $this->assertSame('2026-01-01 10:00:00', $abogado->desactivado_at->format('Y-m-d H:i:s'));
        $this->assertSame($token, $abogado->remember_token);
        $this->assertSame(0, Auditoria::where('accion', 'usuario.desactivado')->count());
    }

    public function test_con_driver_database_se_borran_solo_las_sesiones_del_objetivo(): void
    {
        config(['session.driver' => 'database']);
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        \DB::table('sessions')->insert([
            ['id' => 'a', 'user_id' => $abogado->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'b', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()],
        ]);

        app(DesactivarUsuario::class)->ejecutar($abogado, $admin);

        $this->assertSame(0, \DB::table('sessions')->where('user_id', $abogado->id)->count());
        $this->assertSame(1, \DB::table('sessions')->where('user_id', $admin->id)->count());
    }

    public function test_con_driver_array_no_toca_sessions_ni_falla(): void
    {
        config(['session.driver' => 'array']);
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        \DB::table('sessions')->insert(['id' => 'a', 'user_id' => $abogado->id, 'payload' => '', 'last_activity' => time()]);

        app(DesactivarUsuario::class)->ejecutar($abogado, $admin);

        $this->assertNotNull($abogado->refresh()->desactivado_at);
        $this->assertSame(1, \DB::table('sessions')->where('user_id', $abogado->id)->count());
    }

    public function test_logout_funciona_para_un_usuario_desactivado(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $this->actingAs($abogado);
        $abogado->forceFill(['desactivado_at' => now()])->save();

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_superadmin_puede_desactivar_a_otro_superadmin_si_queda_uno(): void
    {
        $a = $this->superadmin();
        $b = $this->superadmin();

        app(DesactivarUsuario::class)->ejecutar($b, $a);

        $this->assertNotNull($b->refresh()->desactivado_at);
    }

    public function test_admin_de_otra_organizacion_no_esta_autorizado(): void
    {
        $orgA = $this->organizacionActiva('A');
        $orgB = $this->organizacionActiva('B');
        $adminA = $this->usuarioDe($orgA, Rol::AdminOrganizacion);
        $abogadoB = $this->usuarioDe($orgB, Rol::Abogado);

        $this->expectException(AuthorizationException::class);
        app(DesactivarUsuario::class)->ejecutar($abogadoB, $adminA);
    }

    public function test_abogado_no_esta_autorizado_y_admin_no_toca_usuarios_de_plataforma(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $otro = $this->usuarioDe($org, Rol::Asistente);

        try {
            app(DesactivarUsuario::class)->ejecutar($otro, $abogado);
            $this->fail('Debió lanzar AuthorizationException');
        } catch (AuthorizationException) {
        }

        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $super = $this->superadmin();
        $this->expectException(AuthorizationException::class);
        app(DesactivarUsuario::class)->ejecutar($super, $admin);
    }

    public function test_usuario_desactivado_no_puede_iniciar_sesion_con_mensaje_generico(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $abogado->forceFill(['desactivado_at' => now()])->save();

        $this->post('/login', ['email' => $abogado->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => trans('auth.failed')]);
        $this->assertGuest();
    }

    public function test_usuario_desactivado_con_sesion_abierta_es_expulsado(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($abogado)->get('/dashboard')->assertOk();

        $abogado->forceFill(['desactivado_at' => now()])->save();

        $this->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Tu usuario está desactivado.');
        $this->assertGuest();
    }

    public function test_reactivar_devuelve_el_acceso_y_audita(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        app(DesactivarUsuario::class)->ejecutar($abogado, $admin);

        app(ReactivarUsuario::class)->ejecutar($abogado->refresh(), $admin);

        $this->assertNull($abogado->refresh()->desactivado_at);
        $this->assertSame(1, Auditoria::where('accion', 'usuario.reactivado')->where('entidad_id', $abogado->id)->count());
        $this->post('/login', ['email' => $abogado->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($abogado);
    }

    public function test_enlace_de_restablecimiento_no_se_envia_a_desactivados(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $abogado->forceFill(['desactivado_at' => now()])->save();

        $r1 = $this->post('/forgot-password', ['email' => $abogado->email]);
        $r2 = $this->post('/forgot-password', ['email' => 'noexiste@example.com']);

        Notification::assertNothingSent();
        // Misma respuesta que para un correo inexistente (no revela que está desactivado).
        $this->assertSame($r2->getSession()->get('status'), $r1->getSession()->get('status'));
        $this->assertNotNull($r1->getSession()->get('status'));
        $this->assertNull($r1->getSession()->get('errors'));
    }
}
