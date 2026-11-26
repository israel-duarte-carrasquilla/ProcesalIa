<?php

namespace Tests\Feature\Auth;

use App\Acciones\InvitarUsuario;
use App\Enums\Rol;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class VerificacionSinBloqueosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const MIGRACION = '2026_12_01_000002_marcar_correos_existentes_como_verificados.php';

    public function test_el_usuario_exige_verificar_correo(): void
    {
        $this->assertInstanceOf(MustVerifyEmail::class, new User);
    }

    public function test_usuario_no_verificado_no_entra_al_panel_ni_a_casos(): void
    {
        $org = $this->organizacionActiva();
        $u = $this->usuarioDe($org, Rol::Abogado);
        $u->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($u)->get('/dashboard')->assertRedirect(route('verification.notice'));
        $this->actingAs($u)->get('/casos')->assertRedirect(route('verification.notice'));
    }

    public function test_invitado_queda_verificado_al_aceptar_la_invitacion_y_entra(): void
    {
        Notification::fake();
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(InvitarUsuario::class)->ejecutar($org, $admin, 'Eva Sintética', 'eva@sintetico.test', Rol::Abogado);
        $eva = User::where('email', 'eva@sintetico.test')->firstOrFail();
        $this->assertNull($eva->email_verified_at);

        $token = null;
        Notification::assertSentTo($eva, InvitacionUsuario::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->post('/reset-password', [
            'token' => $token, 'email' => 'eva@sintetico.test', 'invitacion' => 1,
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123',
        ])->assertRedirect(route('login'));

        $eva->refresh();
        $this->assertTrue($eva->hasVerifiedEmail());

        $this->post('/login', ['email' => 'eva@sintetico.test', 'password' => 'una-clave-larga-123']);
        $this->get('/dashboard')->assertOk();
        $this->get('/casos')->assertOk();
    }

    public function test_superadmin_verificado_entra_a_plataforma(): void
    {
        $sa = User::factory()->create();
        $sa->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        $this->actingAs($sa)->get('/dashboard')->assertOk();
        $this->actingAs($sa)->get('/plataforma/organizaciones')->assertOk();
    }

    public function test_migracion_marca_como_verificados_a_los_usuarios_existentes(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Solo en SQLite (la prueba reejecuta la migración).');
        }
        $org = $this->organizacionActiva();
        $existente = $this->usuarioDe($org, Rol::Abogado);
        $existente->forceFill(['email_verified_at' => null])->save();
        $pendiente = $this->usuarioDe($org, Rol::Asistente);
        $pendiente->forceFill(['email_verified_at' => null, 'invitacion_aceptada_at' => null])->save();
        $yaVerificado = $this->usuarioDe($org, Rol::Analista);
        $yaVerificado->forceFill(['email_verified_at' => '2026-01-02 03:04:05'])->save();

        (require database_path('migrations/'.self::MIGRACION))->up();

        $this->assertNotNull($existente->fresh()->email_verified_at);
        // La invitación pendiente se verifica al aceptarla.
        $this->assertNull($pendiente->fresh()->email_verified_at);
        $this->assertSame('2026-01-02 03:04:05', $yaVerificado->fresh()->email_verified_at->format('Y-m-d H:i:s'));
    }

    public function test_migracion_no_verifica_a_quien_se_registro_y_sigue_pendiente(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Solo en SQLite (la prueba reejecuta la migración).');
        }
        // El registro siempre fijó invitacion_aceptada_at: eso no prueba el correo.
        $pendiente = \App\Models\Organizacion::create(['nombre' => 'Registrada pendiente', 'origen' => 'registro']);
        $registrante = $this->usuarioDe($pendiente, Rol::AdminOrganizacion);
        $registrante->forceFill(['email_verified_at' => null])->save();

        $aprobada = \App\Models\Organizacion::create(['nombre' => 'Registrada aprobada', 'origen' => 'registro']);
        $aprobada->forceFill(['estado' => 'activa'])->save();
        $yaAprobado = $this->usuarioDe($aprobada, Rol::AdminOrganizacion);
        $yaAprobado->forceFill(['email_verified_at' => null])->save();

        $superadmin = User::factory()->unverified()->create();
        $superadmin->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        (require database_path('migrations/'.self::MIGRACION))->up();

        $this->assertNull($registrante->fresh()->email_verified_at);
        $this->assertNotNull($yaAprobado->fresh()->email_verified_at);
        $this->assertNotNull($superadmin->fresh()->email_verified_at);

        // Ve la pantalla de verificación con su botón de reenvío.
        $this->actingAs($registrante->fresh())->get('/dashboard')->assertRedirect(route('verification.notice'));
        $this->get('/verify-email')->assertOk()->assertSee('Reenviar el enlace');
    }
}
