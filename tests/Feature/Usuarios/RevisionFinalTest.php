<?php

namespace Tests\Feature\Usuarios;

use App\Acciones\CambiarRolUsuario;
use App\Acciones\DesactivarUsuario;
use App\Acciones\InvitarUsuario;
use App\Acciones\ReactivarUsuario;
use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Enums\Rol;
use App\Importacion\ImportadorCasos;
use App\Models\Auditoria;
use App\Models\Seguimiento;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Correcciones de la revisión final del Plan 1b. */
class RevisionFinalTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => Rol::Superadmin])->save();

        return $u->refresh();
    }

    private function pendiente(\App\Models\Organizacion $org, Rol $rol): User
    {
        $u = $this->usuarioDe($org, $rol);
        $u->forceFill(['invitacion_aceptada_at' => null])->save();

        return $u->refresh();
    }

    public function test_admin_autoregistrado_no_figura_como_invitacion_pendiente(): void
    {
        $this->post('/register', [
            'organizacion' => 'Bufete Uno', 'name' => 'Ana', 'email' => 'ana@bufete.test',
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
            'acepta_terminos' => '1',
        ]);

        $u = User::where('email', 'ana@bufete.test')->firstOrFail();
        $this->assertNotNull($u->invitacion_aceptada_at);
    }

    public function test_superadmin_creado_por_comando_no_figura_como_pendiente(): void
    {
        $this->artisan('procesalia:crear-superadmin', ['email' => 'dueno@example.com'])
            ->expectsQuestion('Nombre', 'Dueño')
            ->expectsQuestion('Contraseña', 'una-clave-larga-123')
            ->expectsQuestion('Confirmar contraseña', 'una-clave-larga-123')
            ->assertSuccessful();

        $this->assertNotNull(User::where('email', 'dueno@example.com')->firstOrFail()->invitacion_aceptada_at);
    }

    public function test_aceptar_invitacion_se_audita(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->firstOrFail();
        $token = Password::broker('invitaciones')->createToken($u);

        $this->post('/reset-password', [
            'token' => $token, 'email' => $u->email, 'invitacion' => 1,
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
        ])->assertRedirect(route('login'));

        $a = Auditoria::where('accion', 'usuario.invitacion_aceptada')->where('entidad_id', $u->id)->firstOrFail();
        $this->assertNull($a->antes['invitacion_aceptada_at']);
        $this->assertNotNull($a->despues['invitacion_aceptada_at']);
        $this->assertSame($u->id, $a->user_id);
    }

    public function test_restablecimiento_normal_de_pendiente_tambien_audita_y_el_de_aceptado_no(): void
    {
        $org = $this->organizacionActiva();
        $pendiente = $this->pendiente($org, Rol::Abogado);
        $aceptado = $this->usuarioDe($org, Rol::Abogado);

        foreach ([$pendiente, $aceptado] as $u) {
            $this->post('/reset-password', [
                'token' => Password::broker()->createToken($u), 'email' => $u->email,
                'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame(1, Auditoria::where('accion', 'usuario.invitacion_aceptada')->count());
        $this->assertSame(1, Auditoria::where('accion', 'usuario.invitacion_aceptada')->where('entidad_id', $pendiente->id)->count());
    }

    public function test_usuario_desactivado_no_es_candidato_ni_asignable_en_casos(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $baja = $this->usuarioDe($org, Rol::Abogado);
        $baja->forceFill(['desactivado_at' => now()])->save();
        $seg = $this->seguir($org, $admin, '05001310300120240000100');

        $this->actingAs($admin)->get(route('casos.show', $seg))->assertOk()->assertDontSee($baja->email);
        $this->actingAs($admin)->post(route('casos.asignaciones.store', $seg), ['user_id' => $baja->id])
            ->assertSessionHasErrors('user_id');
        $this->assertSame(0, DB::table('asignaciones')->where('user_id', $baja->id)->count());
    }

    public function test_seguir_caso_rechaza_asignar_a_desactivado(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $baja = $this->usuarioDe($org, Rol::Abogado);
        $baja->forceFill(['desactivado_at' => now()])->save();

        $this->expectException(InvalidArgumentException::class);
        try {
            app(SeguirCaso::class)->ejecutar($org, $admin, Radicado::desdeTexto('05001310300120240000100'), [$baja->id]);
        } finally {
            $this->assertSame(0, Seguimiento::sinAislamiento()->count());
        }
    }

    public function test_importador_ignora_abogado_email_de_desactivado(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $baja = $this->usuarioDe($org, Rol::Abogado);
        $baja->forceFill(['desactivado_at' => now()])->save();

        $r = app(ImportadorCasos::class)->importar($org, $admin, [
            ['fila' => 1, 'grupo' => '', 'radicado' => '05001310300120240000100', 'juzgado_referencia' => '', 'abogado_email' => $baja->email],
        ]);

        $this->assertSame(1, $r->importadas());
        $this->assertSame(0, DB::table('asignaciones')->where('user_id', $baja->id)->count());
        $this->assertNotEmpty(collect($r->filas())->firstWhere('fila', 1)['aviso']);
    }

    public function test_asigna_rol_a_usuario_de_la_organizacion_sin_rol(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);
        DB::table('users')->where('id', $u->id)->update(['rol' => null]);

        app(CambiarRolUsuario::class)->ejecutar($u->refresh(), $admin, Rol::Analista);

        $this->assertSame(Rol::Analista, $u->refresh()->rol);
        $a = Auditoria::where('accion', 'usuario.rol_cambiado')->where('entidad_id', $u->id)->firstOrFail();
        $this->assertNull($a->antes['rol']);
        $this->assertSame('analista', $a->despues['rol']);
    }

    public function test_no_se_asigna_rol_a_usuario_sin_rol_y_sin_organizacion_ni_de_otra_org(): void
    {
        $org = $this->organizacionActiva();
        $otra = $this->organizacionActiva('Otra');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $ajeno = $this->usuarioDe($otra, Rol::Abogado);
        DB::table('users')->where('id', $ajeno->id)->update(['rol' => null]);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(CambiarRolUsuario::class)->ejecutar($ajeno->refresh(), $admin, Rol::Analista);
    }

    public function test_admin_pendiente_no_cuenta_como_otro_admin_al_desactivar(): void
    {
        $org = $this->organizacionActiva();
        $aceptado = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->pendiente($org, Rol::AdminOrganizacion);

        $this->expectException(DomainException::class);
        app(DesactivarUsuario::class)->ejecutar($aceptado, $this->superadmin());
    }

    public function test_admin_pendiente_no_cuenta_como_otro_admin_al_cambiar_rol(): void
    {
        $org = $this->organizacionActiva();
        $aceptado = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $this->pendiente($org, Rol::AdminOrganizacion);

        try {
            app(CambiarRolUsuario::class)->ejecutar($aceptado, $this->superadmin(), Rol::Abogado);
            $this->fail('Debió lanzar DomainException');
        } catch (DomainException) {
            $this->assertSame(Rol::AdminOrganizacion, $aceptado->refresh()->rol);
        }
    }

    public function test_reactivar_audita_correo_y_rol(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);
        $u->forceFill(['desactivado_at' => now()])->save();

        app(ReactivarUsuario::class)->ejecutar($u->refresh(), $admin);

        $a = Auditoria::where('accion', 'usuario.reactivado')->where('entidad_id', $u->id)->firstOrFail();
        $this->assertSame($u->email, $a->despues['email']);
        $this->assertSame('abogado', $a->despues['rol']);
        $this->assertNull($a->despues['desactivado_at']);
    }

    public function test_token_de_restablecimiento_anterior_a_la_desactivacion_es_rechazado(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $u = $this->usuarioDe($org, Rol::Abogado);
        $token = Password::broker()->createToken($u);

        app(DesactivarUsuario::class)->ejecutar($u, $admin);

        $this->post('/reset-password', [
            'token' => $token, 'email' => $u->email,
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
        ])->assertSessionHasErrors('email');
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('una-clave-larga-123', $u->refresh()->password));
    }

    public function test_usuario_sin_organizacion_ni_rol_aparece_como_sin_rol_y_se_desactiva(): void
    {
        $super = $this->superadmin();
        $huerfano = User::factory()->create();
        DB::table('users')->where('id', $huerfano->id)->update(['rol' => null, 'organizacion_id' => null]);

        $this->actingAs($super)->get('/plataforma/usuarios')->assertOk()
            ->assertSee($huerfano->email)->assertSee('Sin rol');

        $this->actingAs($super)->post("/plataforma/usuarios/{$huerfano->id}/desactivar")->assertRedirect();
        $this->assertNotNull($huerfano->refresh()->desactivado_at);
    }

    public function test_reenviar_dos_veces_seguidas_se_rechaza_hasta_pasado_un_minuto(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->firstOrFail();

        try {
            app(InvitarUsuario::class)->reenviar($u, $admin);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame(['Espera un minuto antes de reenviar.'], $e->errors()['usuario']);
        }

        $this->travel(61)->seconds();
        $this->assertTrue(app(InvitarUsuario::class)->reenviar($u, $admin));
        $this->assertSame(1, Auditoria::where('accion', 'usuario.invitacion_reenviada')->count());
    }
}
