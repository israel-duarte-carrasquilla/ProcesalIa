<?php

namespace Tests\Feature\Auth;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Auditoria;
use App\Models\Organizacion;
use App\Models\User;
use App\Notifications\NuevaEmpresaPendiente;
use App\Notifications\NuevaOrganizacionActiva;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class RegistroActivacionTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['rol' => Rol::Superadmin])->save();

        return $u;
    }

    /** @param  array<string, string>  $facturacion */
    private function registrar(array $facturacion = []): User
    {
        $this->post('/register', [
            'organizacion' => 'Bufete Sintético', 'name' => 'Ana Prueba', 'email' => 'ana@sintetico.test',
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123', 'acepta_terminos' => '1',
            ...$facturacion,
        ])->assertSessionHasNoErrors();

        return User::where('email', 'ana@sintetico.test')->firstOrFail();
    }

    private function facturacionCompleta(): array
    {
        return [
            'facturacion_nombre' => 'Bufete Sintético S.A.S.',
            'tipo_identificacion' => 'NIT',
            'numero_identificacion' => '900.123.456-8',
            'correo_facturacion' => 'facturas@sintetico.test',
        ];
    }

    private function verificar(User $user)
    {
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]);

        return $this->actingAs($user)->get($url);
    }

    public function test_registro_envia_correo_de_verificacion(): void
    {
        Notification::fake();

        $user = $this->registrar();

        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_registro_guarda_facturacion_normalizada(): void
    {
        $user = $this->registrar($this->facturacionCompleta());

        $org = $user->organizacion;
        $this->assertSame('Bufete Sintético S.A.S.', $org->facturacion_nombre);
        $this->assertSame('900123456-8', $org->numero_identificacion);
        $this->assertSame('facturas@sintetico.test', $org->correo_facturacion);
        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->estado);
    }

    public function test_facturacion_completa_y_correo_verificado_activa_la_organizacion(): void
    {
        Notification::fake();
        $sa = $this->superadmin();

        $user = $this->registrar($this->facturacionCompleta());
        // Con facturación completa no se pide aprobación manual: se avisará al activarse.
        Notification::assertNotSentTo($sa, NuevaEmpresaPendiente::class);

        $this->verificar($user);

        $org = $user->organizacion->fresh();
        $this->assertSame(EstadoOrganizacion::Activa, $org->estado);
        $this->assertNotNull($org->aprobada_at);

        $audit = Auditoria::where('accion', 'organizacion.activada_automaticamente')->sole();
        $this->assertSame($org->id, $audit->organizacion_id);
        $this->assertSame($user->id, $audit->user_id);
        $this->assertSame('pendiente_aprobacion', $audit->antes['estado']);
        $this->assertSame('activa', $audit->despues['estado']);

        Notification::assertSentTo($sa, NuevaOrganizacionActiva::class, function ($n) use ($sa) {
            $m = $n->toMail($sa);

            return $m->subject === 'Nueva organización activa (registro con facturación completa)'
                && str_contains(implode(' ', $m->introLines), 'Bufete Sintético')
                && str_contains(implode(' ', $m->introLines), 'NIT 900123456-8');
        });

        $this->actingAs($user->fresh())->get('/casos')->assertOk();
    }

    public function test_facturacion_incompleta_sigue_pendiente_tras_verificar(): void
    {
        Notification::fake();
        $sa = $this->superadmin();

        $user = $this->registrar(['tipo_identificacion' => 'CC', 'numero_identificacion' => '1234567']);
        Notification::assertSentTo($sa, NuevaEmpresaPendiente::class);

        $this->verificar($user);

        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $user->organizacion->fresh()->estado);
        $this->assertDatabaseMissing('auditoria', ['accion' => 'organizacion.activada_automaticamente']);
        Notification::assertNotSentTo($sa, NuevaOrganizacionActiva::class);
        $this->actingAs($user->fresh())->get('/casos')->assertRedirect(route('cuenta.estado'));
    }

    public function test_organizacion_rechazada_o_suspendida_no_se_activa(): void
    {
        foreach (['rechazada', 'suspendida'] as $i => $estado) {
            $org = Organizacion::create(['nombre' => "Org $estado", 'origen' => 'registro', ...$this->facturacionCompleta(),
                'numero_identificacion' => '900123456-8']);
            $org->forceFill(['estado' => $estado])->save();
            $user = User::factory()->unverified()->create(['email' => "u$i@sintetico.test"]);
            $user->forceFill(['organizacion_id' => $org->id])->save();

            $this->verificar($user);

            $this->assertTrue($user->fresh()->hasVerifiedEmail());
            $this->assertSame($estado, $org->fresh()->estado->value);
        }
        $this->assertDatabaseMissing('auditoria', ['accion' => 'organizacion.activada_automaticamente']);
    }

    public function test_organizacion_creada_por_superadmin_no_se_activa_al_verificar(): void
    {
        $org = Organizacion::create(['nombre' => 'Org plataforma', 'origen' => 'superadmin', ...$this->facturacionCompleta(),
            'numero_identificacion' => '900123456-8']);
        $user = User::factory()->unverified()->create();
        $user->forceFill(['organizacion_id' => $org->id])->save();

        $this->verificar($user);

        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->fresh()->estado);
    }

    public function test_numero_invalido_guardado_no_activa(): void
    {
        // Datos que no pasarían la validación actual (p. ej. migrados): no se activa.
        $org = Organizacion::create(['nombre' => 'Org dudosa', 'origen' => 'registro', ...$this->facturacionCompleta(),
            'numero_identificacion' => '900123456-1']);
        $user = User::factory()->unverified()->create();
        $user->forceFill(['organizacion_id' => $org->id])->save();

        $this->verificar($user);

        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->fresh()->estado);
    }

    public function test_mensajes_de_validacion_en_espanol(): void
    {
        $r = $this->post('/register', [
            'organizacion' => 'Bufete', 'name' => 'Ana', 'email' => 'ana@sintetico.test',
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123', 'acepta_terminos' => '1',
            'tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456',
            'correo_facturacion' => 'no-es-correo',
        ]);

        $r->assertSessionHasErrors([
            'numero_identificacion' => 'Escribe el NIT con su dígito de verificación separado por guion, por ejemplo 900123456-8.',
            'correo_facturacion' => 'Escribe un correo electrónico válido.',
        ]);

        $r = $this->post('/register', [
            'organizacion' => 'Bufete', 'name' => 'Ana', 'email' => 'ana2@sintetico.test',
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123', 'acepta_terminos' => '1',
            'numero_identificacion' => '1234567',
        ]);
        $r->assertSessionHasErrors(['tipo_identificacion' => 'Indica también el tipo de identificación.']);
        $this->assertDatabaseCount('organizaciones', 0);
    }

    public function test_formulario_muestra_seccion_opcional_de_facturacion(): void
    {
        $this->get('/register')->assertOk()
            ->assertSee('Si completas los datos de facturación, podrás usar ProcesalIA apenas confirmes tu correo.')
            ->assertSee('name="tipo_identificacion"', false)
            ->assertSee('name="numero_identificacion"', false)
            ->assertSee('name="correo_facturacion"', false)
            ->assertSee('name="facturacion_nombre"', false);
    }
}
