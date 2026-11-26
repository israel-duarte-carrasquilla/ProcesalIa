<?php

namespace Tests\Feature;

use App\Acciones\InvitarUsuario;
use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Auditoria;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AltaOrganizacionTest extends TestCase
{
    use RefreshDatabase;

    private function datosRegistro(array $extra = []): array
    {
        return array_merge([
            'organizacion' => 'Bufete Uno',
            'name' => 'Ana Abogada',
            'email' => 'ana@bufete.test',
            'password' => 'una-clave-larga-123',
            'password_confirmation' => 'una-clave-larga-123',
            'acepta_terminos' => '1',
        ], $extra);
    }

    private function usuarioDeOrganizacion(EstadoOrganizacion $estado): User
    {
        $org = Organizacion::create(['nombre' => 'Org', 'origen' => 'registro']);
        $org->forceFill(['estado' => $estado])->save();

        return User::factory()->create(['rol' => Rol::AdminOrganizacion, 'organizacion_id' => $org->id]);
    }

    private function superadmin(): User
    {
        return User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);
    }

    public function test_registro_crea_organizacion_pendiente_y_admin(): void
    {
        $response = $this->post('/register', $this->datosRegistro());

        $response->assertRedirect('/cuenta/estado');
        $this->assertAuthenticated();
        $this->assertSame(1, Organizacion::count());
        $org = Organizacion::first();
        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->estado);
        $this->assertSame('registro', $org->origen);
        $this->assertSame(config('procesalia.terminos_version'), $org->terminos_version_aceptada);
        $this->assertNotNull($org->terminos_aceptados_at);

        $user = User::where('email', 'ana@bufete.test')->first();
        $this->assertSame(Rol::AdminOrganizacion, $user->rol);
        $this->assertSame($org->id, $user->organizacion_id);
    }

    public function test_registro_sin_aceptar_terminos_falla(): void
    {
        $datos = $this->datosRegistro();
        unset($datos['acepta_terminos']);

        $this->post('/register', $datos)->assertSessionHasErrors('acepta_terminos');
        $this->assertSame(0, Organizacion::count());
        $this->assertSame(0, User::count());
    }

    public function test_usuario_de_organizacion_pendiente_ve_pantalla_de_estado(): void
    {
        $user = $this->usuarioDeOrganizacion(EstadoOrganizacion::PendienteAprobacion);

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/cuenta/estado');
        $this->actingAs($user)->get('/cuenta/estado')->assertOk()->assertSee('pendiente de aprobación');
    }

    public function test_usuario_de_organizacion_suspendida_ve_pantalla_de_estado(): void
    {
        $user = $this->usuarioDeOrganizacion(EstadoOrganizacion::Suspendida);

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/cuenta/estado');
        $this->actingAs($user)->get('/cuenta/estado')->assertOk()->assertSee('suspendida');
    }

    public function test_usuario_de_organizacion_activa_accede_al_dashboard(): void
    {
        $user = $this->usuarioDeOrganizacion(EstadoOrganizacion::Activa);

        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    public function test_superadmin_pasa_el_middleware_sin_organizacion(): void
    {
        $this->actingAs($this->superadmin())->get('/dashboard')->assertOk();
    }

    public function test_superadmin_crea_organizacion_activa_con_admin(): void
    {
        Notification::fake();
        $super = $this->superadmin();

        $this->actingAs($super)->post('/plataforma/organizaciones', [
            'organizacion' => 'Bufete Dos',
            'tipo_identificacion' => 'NIT',
            'numero_identificacion' => '900123456-8',
            'name' => 'Beto Admin',
            'email' => 'beto@bufete.test',
        ])->assertRedirect('/plataforma/organizaciones');

        $org = Organizacion::where('nombre', 'Bufete Dos')->first();
        $this->assertSame(EstadoOrganizacion::Activa, $org->estado);
        $this->assertSame('superadmin', $org->origen);
        $this->assertSame($super->id, $org->aprobada_por);
        $this->assertNotNull($org->aprobada_at);

        $admin = User::where('email', 'beto@bufete.test')->first();
        $this->assertSame(Rol::AdminOrganizacion, $admin->rol);
        $this->assertSame($org->id, $admin->organizacion_id);
        Notification::assertSentTo($admin, InvitacionUsuario::class);
        $this->assertDatabaseHas('auditoria', ['accion' => 'organizacion.creada', 'entidad_id' => $org->id]);
    }

    public function test_superadmin_aprueba_registro(): void
    {
        $org = Organizacion::create(['nombre' => 'Org', 'origen' => 'registro']);

        $this->actingAs($this->superadmin())->post("/plataforma/organizaciones/{$org->id}/aprobar")
            ->assertRedirect('/plataforma/organizaciones');

        $this->assertSame(EstadoOrganizacion::Activa, $org->fresh()->estado);
    }

    public function test_superadmin_rechaza_y_suspende(): void
    {
        $super = $this->superadmin();
        $a = Organizacion::create(['nombre' => 'A', 'origen' => 'registro']);
        $b = Organizacion::create(['nombre' => 'B', 'origen' => 'registro']);
        $b->aprobar($super);

        $this->actingAs($super)->post("/plataforma/organizaciones/{$a->id}/rechazar");
        $this->actingAs($super)->post("/plataforma/organizaciones/{$b->id}/suspender");

        $this->assertSame(EstadoOrganizacion::Rechazada, $a->fresh()->estado);
        $this->assertSame(EstadoOrganizacion::Suspendida, $b->fresh()->estado);
    }

    public function test_admin_organizacion_no_accede_a_plataforma(): void
    {
        $user = $this->usuarioDeOrganizacion(EstadoOrganizacion::Activa);

        $this->actingAs($user)->get('/plataforma/organizaciones')->assertForbidden();
        $this->actingAs($user)->post('/plataforma/organizaciones', [])->assertForbidden();
    }

    public function test_comando_crea_superadmin(): void
    {
        $this->artisan('procesalia:crear-superadmin', ['email' => 'root@procesalia.test'])
            ->expectsQuestion('Nombre', 'Root')
            ->expectsQuestion('Contraseña', 'clave-muy-larga-123')
            ->expectsQuestion('Confirmar contraseña', 'clave-muy-larga-123')
            ->assertExitCode(0);

        $user = User::where('email', 'root@procesalia.test')->first();
        $this->assertSame(Rol::Superadmin, $user->rol);
        $this->assertNull($user->organizacion_id);
        $this->assertTrue(Hash::check('clave-muy-larga-123', $user->password));
    }

    public function test_comando_rechaza_contrasena_corta_y_email_existente(): void
    {
        $this->artisan('procesalia:crear-superadmin', ['email' => 'root@procesalia.test'])
            ->expectsQuestion('Nombre', 'Root')
            ->expectsQuestion('Contraseña', 'corta')
            ->expectsQuestion('Confirmar contraseña', 'corta')
            ->assertExitCode(1);
        $this->assertSame(0, User::count());

        User::factory()->create(['email' => 'root@procesalia.test']);
        $this->artisan('procesalia:crear-superadmin', ['email' => 'root@procesalia.test'])->assertExitCode(1);
    }

    public function test_si_falla_la_creacion_del_admin_no_queda_organizacion(): void
    {
        Notification::fake();
        $super = $this->superadmin();
        $antes = Organizacion::count();

        $this->app->instance(InvitarUsuario::class, new class extends InvitarUsuario
        {
            public function crear(?Organizacion $org, User $por, string $nombre, string $email, Rol $rol): User
            {
                throw ValidationException::withMessages(['email' => 'Ese correo ya está registrado en ProcesalIA.']);
            }
        });

        $this->actingAs($super)->post('/plataforma/organizaciones', [
            'organizacion' => 'Nueva SAS', 'tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456-8', 'name' => 'Beto', 'email' => 'beto@nueva.test',
        ])->assertSessionHasErrors('email');

        $this->assertSame($antes, Organizacion::count());
        $this->assertSame(0, Auditoria::where('accion', 'organizacion.creada')->count());
        Notification::assertNothingSent();
    }
}
