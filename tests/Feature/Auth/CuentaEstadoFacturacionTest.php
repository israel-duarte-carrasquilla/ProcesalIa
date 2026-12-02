<?php

namespace Tests\Feature\Auth;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\User;
use App\Notifications\NuevaOrganizacionActiva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Página de cuenta pendiente: confirmar correo y completar la facturación para activarse. */
class CuentaEstadoFacturacionTest extends TestCase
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

    public function test_pagina_de_estado_pide_confirmar_correo_y_completar_facturacion(): void
    {
        $user = $this->registrar();

        $this->actingAs($user)->get('/cuenta/estado')->assertOk()
            ->assertSee('Confirma tu correo')
            ->assertSee('Completa los datos de facturación');
    }

    public function test_completar_facturacion_desde_estado_activa_si_el_correo_ya_esta_verificado(): void
    {
        Notification::fake();
        $sa = $this->superadmin();
        $user = $this->registrar();
        $this->verificar($user);
        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $user->organizacion->fresh()->estado);

        $this->actingAs($user->fresh())->post('/cuenta/facturacion', $this->facturacionCompleta())
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $org = $user->organizacion->fresh();
        $this->assertSame(EstadoOrganizacion::Activa, $org->estado);
        $this->assertSame('900123456-8', $org->numero_identificacion);
        $this->assertDatabaseHas('auditoria', ['accion' => 'organizacion.activada_automaticamente', 'organizacion_id' => $org->id]);
        Notification::assertSentTo($sa, NuevaOrganizacionActiva::class);
    }

    public function test_completar_facturacion_sin_verificar_no_activa(): void
    {
        $user = $this->registrar();

        $this->actingAs($user)->post('/cuenta/facturacion', $this->facturacionCompleta())
            ->assertSessionHasNoErrors()->assertRedirect(route('cuenta.estado'));

        $org = $user->organizacion->fresh();
        $this->assertSame('900123456-8', $org->numero_identificacion);
        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->estado);

        // Al verificar después, se activa.
        $this->verificar($user->fresh());
        $this->assertSame(EstadoOrganizacion::Activa, $org->fresh()->estado);
    }

    public function test_completar_facturacion_valida_igual_que_el_superadmin(): void
    {
        $user = $this->registrar();

        $this->actingAs($user)->post('/cuenta/facturacion', ['tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456-1'])
            ->assertSessionHasErrors([
                'numero_identificacion' => 'El dígito de verificación del NIT no es correcto (debería ser 8).',
                'correo_facturacion' => 'El correo de facturación es obligatorio.',
            ]);
    }

    public function test_solo_el_admin_de_una_organizacion_registrada_pendiente_completa_facturacion(): void
    {
        $user = $this->registrar();
        $asistente = User::factory()->create(['rol' => Rol::Asistente]);
        $asistente->forceFill(['rol' => Rol::Asistente, 'organizacion_id' => $user->organizacion_id])->save();

        $this->actingAs($asistente)->post('/cuenta/facturacion', $this->facturacionCompleta())->assertForbidden();

        $user->organizacion->forceFill(['estado' => 'rechazada'])->save();
        $this->actingAs($user->fresh())->post('/cuenta/facturacion', $this->facturacionCompleta())->assertForbidden();
        $this->assertNull($user->organizacion->fresh()->numero_identificacion);
    }

    private function restablecerClave(User $user): void
    {
        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);
        $this->post('/logout');
        $this->post('/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'otra-clave-larga-123', 'password_confirmation' => 'otra-clave-larga-123',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
    }

    public function test_restablecer_la_clave_antes_del_enlace_verifica_y_activa_una_sola_vez(): void
    {
        Notification::fake();
        $sa = $this->superadmin();
        $user = $this->registrar($this->facturacionCompleta());

        $this->restablecerClave($user);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame(EstadoOrganizacion::Activa, $user->organizacion->fresh()->estado);
        Notification::assertSentToTimes($sa, NuevaOrganizacionActiva::class, 1);

        // Ni el enlace de verificación ni otro restablecimiento repiten la activación.
        $this->verificar($user->fresh());
        $this->restablecerClave($user->fresh());
        Notification::assertSentToTimes($sa, NuevaOrganizacionActiva::class, 1);
        $this->assertSame(1, \App\Models\Auditoria::where('accion', 'organizacion.activada_automaticamente')->count());
    }

    public function test_con_facturacion_completa_y_correo_sin_confirmar_pide_confirmar_el_correo(): void
    {
        $user = $this->registrar($this->facturacionCompleta());

        $this->actingAs($user)->get('/cuenta/estado')->assertOk()
            ->assertSee('Confirma tu correo')
            ->assertSee('Apenas confirmes tu correo, podrás usar ProcesalIA.')
            ->assertDontSee('Un integrante');
    }

    public function test_reenviar_el_enlace_desde_estado_muestra_mensaje_en_espanol(): void
    {
        Notification::fake();
        $user = $this->registrar();

        $this->actingAs($user)->from('/cuenta/estado')->post('/email/verification-notification')
            ->assertRedirect('/cuenta/estado');

        $this->get('/cuenta/estado')
            ->assertSee('Te enviamos un nuevo enlace de verificación a tu correo.')
            ->assertDontSee('verification-link-sent');
    }

    public function test_falla_del_correo_al_reenviar_no_da_error_500(): void
    {
        $user = $this->registrar();
        $this->mock(\Illuminate\Contracts\Notifications\Dispatcher::class)
            ->shouldReceive('send')->andThrow(new \RuntimeException('smtp'));

        $this->actingAs($user)->from('/cuenta/estado')->post('/email/verification-notification')
            ->assertRedirect('/cuenta/estado');

        $this->get('/cuenta/estado')->assertOk()
            ->assertSee('No pudimos enviar el correo; intenta de nuevo en unos minutos.');
    }

    public function test_perfil_sin_correo_verificado_en_espanol(): void
    {
        $user = $this->registrar();

        $this->actingAs($user)->get('/profile')->assertOk()
            ->assertSee('Tu correo no está confirmado.')
            ->assertSee('Reenviar el enlace de confirmación')
            ->assertDontSee('Your email address is unverified.');
    }
}
