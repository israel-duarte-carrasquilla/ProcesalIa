<?php

namespace Tests\Feature\Seguridad;

use App\Enums\Rol;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Endurecimiento web: cabeceras, límites de intentos, contraseñas y verificación. */
class EndurecimientoWebTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const CLAVE_VALIDA = 'una-clave-larga-123';

    // ------------------------------------------------------------------ cabeceras

    public function test_toda_respuesta_web_lleva_las_cabeceras_de_seguridad(): void
    {
        $r = $this->get('/');

        $r->assertHeader('X-Frame-Options', 'DENY');
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $r->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $r->assertHeaderMissing('Strict-Transport-Security'); // sin HTTPS no se anuncia HSTS
    }

    public function test_hsts_solo_en_produccion_y_por_https(): void
    {
        $this->app['env'] = 'production';

        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    // ------------------------------------------------------------------ límites de intentos

    public function test_pedir_enlace_de_recuperacion_tiene_limite_de_intentos(): void
    {
        Notification::fake();
        for ($i = 0; $i < 6; $i++) {
            $this->post('/forgot-password', ['email' => "nadie{$i}@example.com"])->assertStatus(302);
        }

        $this->post('/forgot-password', ['email' => 'otro@example.com'])->assertStatus(429);
    }

    public function test_restablecer_contrasena_tiene_limite_de_intentos(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/reset-password', ['token' => 'x', 'email' => 'a@example.com', 'password' => self::CLAVE_VALIDA, 'password_confirmation' => self::CLAVE_VALIDA]);
        }

        $this->post('/reset-password', ['token' => 'x', 'email' => 'a@example.com'])->assertStatus(429);
    }

    public function test_confirmar_y_cambiar_contrasena_tienen_limite_de_intentos(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($user)->post('/confirm-password', ['password' => 'equivocada']);
        }
        $this->actingAs($user)->post('/confirm-password', ['password' => 'equivocada'])->assertStatus(429);

        // Cada ruta tiene su propio cupo: agotar el de confirmar no bloquea cambiar la contraseña.
        $this->actingAs($user)->put('/password', ['current_password' => 'equivocada'])->assertStatus(302);
        for ($i = 1; $i < 6; $i++) {
            $this->actingAs($user)->put('/password', ['current_password' => 'equivocada']);
        }
        $this->actingAs($user)->put('/password', ['current_password' => 'equivocada'])->assertStatus(429);
    }

    public function test_importacion_tiene_limite_de_intentos(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($admin)->post('/importacion', [])->assertStatus(302); // falla de validación, pero cuenta
        }

        $this->actingAs($admin)->post('/importacion', [])->assertStatus(429);
    }

    public function test_las_listas_en_cascada_no_gastan_el_cupo_de_importacion(): void
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($admin)->getJson('/casos/juzgados/departamentos')->assertOk();
        }

        $this->actingAs($admin)->post('/importacion', [])->assertStatus(302);
    }

    public function test_el_formulario_de_contacto_no_gasta_el_cupo_de_recuperacion(): void
    {
        Notification::fake();
        for ($i = 0; $i < 6; $i++) {
            $this->post('/contacto', []);
        }

        for ($i = 0; $i < 6; $i++) {
            $this->post('/forgot-password', ['email' => "nadie{$i}@example.com"])->assertStatus(302);
        }
    }

    // ------------------------------------------------------------------ recuperación sin enumerar

    public function test_recuperacion_responde_igual_si_el_correo_existe_o_no(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $existe = $this->post('/forgot-password', ['email' => $user->email]);
        $noExiste = $this->post('/forgot-password', ['email' => 'nadie@example.com']);

        $existe->assertSessionHasNoErrors();
        $noExiste->assertSessionHasNoErrors();
        $this->assertSame($existe->getSession()->get('status'), $noExiste->getSession()->get('status'));
        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_pedir_dos_veces_el_enlace_no_revela_que_el_correo_existe(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors(); // el broker la limita
        $segunda = session('status');
        $this->post('/forgot-password', ['email' => 'nadie@example.com']);

        $this->assertNotNull($segunda);
        $this->assertSame(session('status'), $segunda);
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_el_enlace_de_recuperacion_vence_a_los_30_minutos(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->post('/forgot-password', ['email' => $user->email]);
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->travel(31)->minutes();
        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => self::CLAVE_VALIDA, 'password_confirmation' => self::CLAVE_VALIDA])
            ->assertSessionHasErrors('email');
        $this->assertFalse(Hash::check(self::CLAVE_VALIDA, $user->fresh()->password));
    }

    // ------------------------------------------------------------------ contraseñas

    public function test_contrasena_nueva_exige_10_caracteres_con_letras_y_numeros(): void
    {
        $user = User::factory()->create();
        foreach (['corta-1', 'solo-letras-largas', '12345678901'] as $mala) {
            $this->actingAs($user)->put('/password', ['current_password' => 'password', 'password' => $mala, 'password_confirmation' => $mala])
                ->assertSessionHasErrorsIn('updatePassword', 'password');
            $this->travel(1)->minutes(); // no topar el límite de intentos
        }

        $this->actingAs($user)->put('/password', ['current_password' => 'password', 'password' => self::CLAVE_VALIDA, 'password_confirmation' => self::CLAVE_VALIDA])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::CLAVE_VALIDA, $user->fresh()->password));
    }

    public function test_los_errores_de_la_contrasena_salen_en_espanol(): void
    {
        $r = $this->post('/register', ['password' => 'corta', 'password_confirmation' => 'corta']);
        $errores = implode(' ', session('errors')->get('password'));

        $this->assertStringContainsString('al menos 10 caracteres', $errores);
        $this->assertStringContainsString('al menos un número', $errores);
        $this->assertStringNotContainsString('must', $errores);
    }

    public function test_los_formularios_explican_la_regla_de_la_contrasena(): void
    {
        $this->get('/register')->assertSee('Mínimo 10 caracteres, con letras y números.');
        $user = User::factory()->create();
        $this->actingAs($user)->get('/profile')->assertSee('Mínimo 10 caracteres, con letras y números.');
    }

    // ------------------------------------------------------------------ plataforma

    public function test_plataforma_exige_correo_verificado(): void
    {
        $su = User::factory()->unverified()->create();
        $su->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        $this->actingAs($su)->get('/plataforma/organizaciones')->assertRedirect(route('verification.notice'));

        $su->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($su)->get('/plataforma/organizaciones')->assertOk();
    }

    // ------------------------------------------------------------------ portal

    public function test_el_portal_no_pide_una_vista_de_otro_host(): void
    {
        Http::fake();
        $r = new ResultadoPortal(1, 't.pdf', null, null, null, 'https://evil.example/c/document_library/find_file_entry?fileEntryId=1');

        try {
            app(ClientePortal::class)->urlPdf($r);
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
        }
        Http::assertNothingSent();
    }

    public function test_el_portal_no_sigue_una_redireccion_a_otro_host(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.example/robar'])]);

        try {
            app(ClientePortal::class)->buscarPrimeraPagina('"x"');
            $this->fail('Debió lanzar ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            $this->assertStringContainsString('evil.example', $e->getMessage());
        }
        Http::assertSentCount(1);
    }
}
