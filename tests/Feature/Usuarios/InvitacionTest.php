<?php

namespace Tests\Feature\Usuarios;

use App\Acciones\InvitarUsuario;
use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Auditoria;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class InvitacionTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => Rol::Superadmin])->save();

        return $u->refresh();
    }

    /** Captura el token del correo enviado. */
    private function tokenEnviado(User $usuario): string
    {
        $token = null;
        Notification::assertSentTo($usuario, InvitacionUsuario::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    private function aceptar(string $token, string $email, string $clave = 'una-clave-larga-123')
    {
        return $this->post('/reset-password', [
            'token' => $token, 'email' => $email, 'invitacion' => 1,
            'password' => $clave, 'password_confirmation' => $clave,
        ]);
    }

    public function test_admin_invita_abogado_con_rol_org_notificacion_y_auditoria(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $r = app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana Pérez', '  Ana@Bufete.TEST ', Rol::Abogado);

        $u = User::where('email', 'ana@bufete.test')->firstOrFail();
        $this->assertSame(Rol::Abogado, $u->rol);
        $this->assertSame($org->id, $u->organizacion_id);
        $this->assertNull($u->invitacion_aceptada_at);
        $this->assertTrue($r->correoEnviado());
        Notification::assertSentTo($u, InvitacionUsuario::class);
        $this->assertSame(1, Auditoria::where('accion', 'usuario.invitado')->where('entidad_id', $u->id)->count());
    }

    public function test_correo_del_mensaje_tiene_asunto_y_boton(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva('Bufete Uno');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->first();

        $mail = (new InvitacionUsuario('tok', 'Bufete Uno'))->toMail($u);
        $this->assertSame('Te invitaron a ProcesalIA', $mail->subject);
        $this->assertSame('Definir mi contraseña', $mail->actionText);
        $this->assertStringContainsString('invitacion=1', $mail->actionUrl);
        $this->assertStringContainsString('email=ana%40bufete.test', $mail->actionUrl);
    }

    public function test_superadmin_invita_rol_de_plataforma(): void
    {
        Notification::fake();
        $r = app(InvitarUsuario::class)->ejecutar(null, $this->superadmin(), 'Fin', 'fin@procesalia.test', Rol::FinanzasPlataforma);

        $this->assertNull($r->usuario->organizacion_id);
        $this->assertSame(Rol::FinanzasPlataforma, $r->usuario->refresh()->rol);
    }

    public function test_admin_no_puede_invitar_rol_de_plataforma(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        $this->expectException(AuthorizationException::class);
        try {
            app(InvitarUsuario::class)->ejecutar(null, $admin, 'X', 'x@x.test', Rol::Superadmin);
        } finally {
            $this->assertSame(0, User::where('email', 'x@x.test')->count());
        }
    }

    public function test_admin_de_otra_organizacion_no_puede_invitar(): void
    {
        Notification::fake();
        $a = $this->organizacionActiva('A');
        $b = $this->organizacionActiva('B');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);

        $this->expectException(AuthorizationException::class);
        app(InvitarUsuario::class)->ejecutar($b, $adminA, 'X', 'x@x.test', Rol::Abogado);
    }

    public function test_actor_desactivado_no_puede_invitar(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $admin->forceFill(['desactivado_at' => now()])->save();

        $this->expectException(AuthorizationException::class);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'X', 'x@x.test', Rol::Abogado);
    }

    public function test_rol_de_plataforma_con_organizacion_es_error_de_validacion(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();

        $this->expectException(ValidationException::class);
        app(InvitarUsuario::class)->ejecutar($org, $this->superadmin(), 'X', 'x@x.test', Rol::Superadmin);
    }

    public function test_correo_existente_en_otra_organizacion_da_error_sin_revelarla(): void
    {
        Notification::fake();
        $a = $this->organizacionActiva('Secreta SAS');
        $b = $this->organizacionActiva('B');
        $this->usuarioDe($a, Rol::Abogado)->forceFill(['email' => 'dup@x.test'])->save();
        $adminB = $this->usuarioDe($b, Rol::AdminOrganizacion);

        try {
            app(InvitarUsuario::class)->ejecutar($b, $adminB, 'Dup', 'DUP@x.test', Rol::Abogado);
            $this->fail('Debió fallar');
        } catch (ValidationException $e) {
            $this->assertSame(['Ese correo ya está registrado en ProcesalIA.'], $e->errors()['email']);
            $this->assertStringNotContainsString('Secreta', json_encode($e->errors()));
        }
    }

    public function test_enlace_define_contrasena_marca_aceptada_y_permite_ingresar(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->first();
        $token = $this->tokenEnviado($u);

        $this->get("/reset-password/{$token}?email=ana%40bufete.test&invitacion=1")
            ->assertOk()->assertSee('Define tu contraseña')->assertSee('name="invitacion"', false);

        $this->aceptar($token, 'ana@bufete.test')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Contraseña definida. Ya puedes ingresar.');

        $this->assertNotNull($u->refresh()->invitacion_aceptada_at);
        $this->assertTrue(Hash::check('una-clave-larga-123', $u->password));

        $this->post('/login', ['email' => 'ana@bufete.test', 'password' => 'una-clave-larga-123']);
        $this->assertAuthenticatedAs($u);
    }

    public function test_enlace_usado_dos_veces_es_invalido(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $token = $this->tokenEnviado(User::where('email', 'ana@bufete.test')->first());

        $this->aceptar($token, 'ana@bufete.test');
        $this->aceptar($token, 'ana@bufete.test', 'otra-clave-larga-456')
            ->assertSessionHasErrors(['email' => 'El enlace ya no es válido. Pide a tu administrador que te reenvíe la invitación.']);
    }

    public function test_token_de_mas_de_siete_dias_es_invalido(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->first();
        $token = $this->tokenEnviado($u);

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->aceptar($token, 'ana@bufete.test')
            ->assertSessionHasErrors(['email' => 'El enlace ya no es válido. Pide a tu administrador que te reenvíe la invitación.']);
        $this->assertNull($u->refresh()->invitacion_aceptada_at);
    }

    public function test_token_de_seis_dias_sigue_valido(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $token = $this->tokenEnviado(User::where('email', 'ana@bufete.test')->first());

        $this->travel(6)->days();
        $this->aceptar($token, 'ana@bufete.test')->assertRedirect(route('login'));
    }

    public function test_fallo_del_transporte_deja_usuario_creado_sin_excepcion(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        // Transporte real hacia un puerto cerrado: el envío lanza una excepción.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);

        $r = app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);

        $this->assertFalse($r->correoEnviado());
        $this->assertTrue(User::where('email', 'ana@bufete.test')->exists());
    }

    public function test_reenviar_emite_token_nuevo_e_invalida_el_anterior(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->first();
        $viejo = $this->tokenEnviado($u);

        $this->travel(2)->minutes(); // pasa el límite de reenvío
        $this->assertTrue(app(InvitarUsuario::class)->reenviar($u, $admin));
        $this->assertSame(1, Auditoria::where('accion', 'usuario.invitacion_reenviada')->where('entidad_id', $u->id)->count());

        $this->aceptar($viejo, 'ana@bufete.test')->assertSessionHasErrors('email');
        $this->assertNull($u->refresh()->invitacion_aceptada_at);
    }

    public function test_no_se_reenvia_a_quien_ya_acepto_ni_con_otro_admin(): void
    {
        Notification::fake();
        $a = $this->organizacionActiva('A');
        $b = $this->organizacionActiva('B');
        $adminA = $this->usuarioDe($a, Rol::AdminOrganizacion);
        $adminB = $this->usuarioDe($b, Rol::AdminOrganizacion);
        $ana = $this->usuarioDe($a, Rol::Abogado);
        $ana->forceFill(['invitacion_aceptada_at' => now()])->save();

        try {
            app(InvitarUsuario::class)->reenviar($ana, $adminA);
            $this->fail('Debió fallar');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('usuario', $e->errors());
        }

        $desactivado = $this->usuarioDe($a, Rol::Abogado);
        $desactivado->forceFill(['invitacion_aceptada_at' => null, 'desactivado_at' => now()])->save();
        try {
            app(InvitarUsuario::class)->reenviar($desactivado, $adminA);
            $this->fail('Debió fallar');
        } catch (ValidationException $e) {
            $this->assertSame(['Este usuario está desactivado.'], $e->errors()['usuario']);
        }

        $pendiente = $this->usuarioDe($a, Rol::Abogado);
        $pendiente->forceFill(['invitacion_aceptada_at' => null])->save();
        $this->expectException(AuthorizationException::class);
        app(InvitarUsuario::class)->reenviar($pendiente, $adminB);
    }

    public function test_usuario_desactivado_no_puede_aceptar_invitacion(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->first();
        $token = $this->tokenEnviado($u);
        $u->forceFill(['desactivado_at' => now()])->save();

        $this->aceptar($token, 'ana@bufete.test')->assertSessionHasErrors('email');
        $this->assertNull($u->refresh()->invitacion_aceptada_at);
    }

    public function test_comando_probar_correo_envia_un_correo(): void
    {
        $this->artisan('procesalia:probar-correo', ['email' => 'dueno@example.com'])
            ->expectsOutput('Correo enviado a dueno@example.com')
            ->assertExitCode(0);

        $mensajes = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $mensajes);
        $this->assertSame('Prueba de correo ProcesalIA', $mensajes[0]->getOriginalMessage()->getSubject());
    }

    public function test_comando_probar_correo_informa_error_de_transporte(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);

        $this->artisan('procesalia:probar-correo', ['email' => 'dueno@example.com'])
            ->expectsOutputToContain('Error al enviar:')
            ->assertExitCode(1);
    }

    public function test_comando_probar_correo_rechaza_correo_invalido(): void
    {
        $this->artisan('procesalia:probar-correo', ['email' => 'no-es-correo'])->assertExitCode(1);
    }

    private function invitado(): array
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
        $u = User::where('email', 'ana@bufete.test')->first();

        return [$u, $this->tokenEnviado($u)];
    }

    private const ENLACE_INVALIDO = 'El enlace ya no es válido. Pide a tu administrador que te reenvíe la invitación.';

    public function test_token_de_restablecimiento_no_sirve_como_invitacion(): void
    {
        Notification::fake();
        [$u] = $this->invitado();
        $reset = Password::broker()->createToken($u);

        $this->aceptar($reset, $u->email)->assertSessionHasErrors(['email' => self::ENLACE_INVALIDO]);
        $this->assertNull($u->refresh()->invitacion_aceptada_at);
    }

    public function test_token_de_invitacion_no_sirve_en_el_restablecimiento_normal(): void
    {
        Notification::fake();
        [$u, $token] = $this->invitado();

        $this->post('/reset-password', [
            'token' => $token, 'email' => $u->email,
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
        ])->assertSessionHasErrors('email');
        $this->assertNull($u->refresh()->invitacion_aceptada_at);
    }

    public function test_token_de_restablecimiento_viejo_no_vale_siete_dias_con_invitacion(): void
    {
        Notification::fake();
        [$u] = $this->invitado();
        $reset = Password::broker()->createToken($u);

        $this->travel(2)->hours();
        $this->aceptar($reset, $u->email)->assertSessionHasErrors(['email' => self::ENLACE_INVALIDO]);
    }

    public function test_token_de_invitacion_de_usuario_que_ya_acepto_es_invalido(): void
    {
        Notification::fake();
        [$u, $token] = $this->invitado();
        $u->forceFill(['invitacion_aceptada_at' => now()])->save();

        $this->aceptar($token, $u->email, 'otra-clave-larga-456')
            ->assertSessionHasErrors(['email' => self::ENLACE_INVALIDO]);
        $this->assertFalse(Hash::check('otra-clave-larga-456', $u->refresh()->password));
    }

    public function test_restablecimiento_normal_marca_la_invitacion_como_aceptada(): void
    {
        Notification::fake();
        [$u] = $this->invitado();
        $reset = Password::broker()->createToken($u);

        $this->post('/reset-password', [
            'token' => $reset, 'email' => $u->email,
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
        ])->assertRedirect(route('login'));
        $this->assertNotNull($u->refresh()->invitacion_aceptada_at);
    }

    public function test_ejecutar_dentro_de_transaccion_revertida_no_envia_correo(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        try {
            \DB::transaction(function () use ($org, $admin) {
                app(InvitarUsuario::class)->ejecutar($org, $admin, 'Ana', 'ana@bufete.test', Rol::Abogado);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        Notification::assertNothingSent();
        $this->assertSame(0, User::where('email', 'ana@bufete.test')->count());
    }

    public function test_no_se_invita_a_organizacion_no_activa(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $org->forceFill(['estado' => EstadoOrganizacion::Suspendida])->save();

        try {
            app(InvitarUsuario::class)->ejecutar($org, $this->superadmin(), 'Ana', 'ana@bufete.test', Rol::Abogado);
            $this->fail('Debió fallar');
        } catch (ValidationException $e) {
            $this->assertSame(['La organización no está activa.'], $e->errors()['organizacion']);
        }
        Notification::assertNothingSent();
    }
}
