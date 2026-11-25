<?php

namespace Tests\Feature\Publico;

use App\Mail\NuevaSolicitudContacto;
use App\Models\SolicitudContacto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PortadaContactoTest extends TestCase
{
    use RefreshDatabase;

    private function datos(array $extra = []): array
    {
        return array_merge([
            'nombre' => 'Ana Pérez',
            'empresa' => 'Pérez Abogados',
            'correo' => 'ana@perez.test',
            'telefono' => '3001234567',
            'casos_aproximados' => 120,
            'mensaje' => 'Quiero una cotización.',
            'acepta_tratamiento' => '1',
            'sitio_web' => '',
        ], $extra);
    }

    public function test_portada_para_invitados(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Registrar mi empresa')
            ->assertSee('Próximamente')
            ->assertSee('Vigilancia de procesos judiciales sin perder un solo auto')
            ->assertDontSee('Laravel');
    }

    public function test_contacto_valido_guarda_y_envia_correo(): void
    {
        Mail::fake();
        config(['procesalia.correo_cotizaciones' => 'cotiza@solutiontech.lat']);

        $this->post('/contacto', $this->datos())
            ->assertRedirect('/#contacto')
            ->assertSessionHas('contacto_ok', 'Gracias, te contactaremos pronto.');

        $this->assertDatabaseHas('solicitudes_contacto', [
            'correo' => 'ana@perez.test', 'empresa' => 'Pérez Abogados', 'correo_enviado' => true,
        ]);
        Mail::assertSent(NuevaSolicitudContacto::class, fn ($m) => $m->hasTo('cotiza@solutiontech.lat')
            && $m->hasReplyTo('ana@perez.test')
            && $m->envelope()->subject === 'Nueva solicitud de información: Pérez Abogados');
        $this->assertNotNull(SolicitudContacto::first()->ip);
    }

    public function test_asunto_sin_saltos_de_linea(): void
    {
        $m = new NuevaSolicitudContacto(new SolicitudContacto(['empresa' => "X\r\nBcc: a@b.c", 'nombre' => "N\nM", 'correo' => 'a@b.test']));
        $this->assertStringNotContainsString("\n", $m->envelope()->subject);
    }

    public function test_limites_de_campos(): void
    {
        Mail::fake();
        $this->post('/contacto', $this->datos(['casos_aproximados' => 100001]))->assertSessionHasErrors('casos_aproximados');
        $this->post('/contacto', $this->datos(['mensaje' => str_repeat('a', 2001)]))->assertSessionHasErrors('mensaje');
        $this->post('/contacto', $this->datos(['casos_aproximados' => 100000, 'mensaje' => str_repeat('a', 2000)]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('solicitudes_contacto', 1);
    }

    public function test_depuracion_borra_ip_a_6_meses_y_filas_a_24(): void
    {
        $nueva = fn (string $c, $fecha) => tap(SolicitudContacto::create(['nombre' => 'a', 'empresa' => 'b', 'correo' => $c, 'ip' => '1.2.3.4']),
            fn ($s) => $s->forceFill(['created_at' => $fecha])->save());
        $reciente = $nueva('reciente@x.test', now()->subMonths(5));
        $media = $nueva('media@x.test', now()->subMonths(7));
        $vieja = $nueva('vieja@x.test', now()->subMonths(25));

        $this->artisan('procesalia:depurar-contactos')->assertSuccessful();

        $this->assertSame('1.2.3.4', $reciente->fresh()->ip);
        $this->assertNull($media->fresh()->ip);
        $this->assertNotNull($media->fresh());
        $this->assertNull(SolicitudContacto::find($vieja->id));
    }

    public function test_honeypot_finge_exito_sin_guardar(): void
    {
        Mail::fake();

        $this->post('/contacto', $this->datos(['sitio_web' => 'http://spam.test']))
            ->assertRedirect('/#contacto')
            ->assertSessionHas('contacto_ok');

        $this->assertDatabaseCount('solicitudes_contacto', 0);
        Mail::assertNothingSent();
    }

    public function test_exige_aceptar_tratamiento(): void
    {
        $this->post('/contacto', $this->datos(['acepta_tratamiento' => null]))
            ->assertSessionHasErrors('acepta_tratamiento');
        $this->assertDatabaseCount('solicitudes_contacto', 0);
    }

    public function test_falla_de_correo_no_rompe_el_envio(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp caído'));

        $this->post('/contacto', $this->datos())
            ->assertRedirect('/#contacto')
            ->assertSessionHas('contacto_ok');

        $this->assertDatabaseHas('solicitudes_contacto', ['correo' => 'ana@perez.test', 'correo_enviado' => false]);
    }

    public function test_limite_de_envios(): void
    {
        Mail::fake();
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/contacto', $this->datos())->assertStatus(302);
        }
        $this->post('/contacto', $this->datos())->assertStatus(429);
    }

    public function test_paginas_legales(): void
    {
        $v = config('procesalia.terminos_version');
        foreach (['/terminos', '/privacidad'] as $ruta) {
            $this->get($ruta)->assertOk()->assertSee("Borrador en revisión — versión {$v}", false);
        }
        $this->get('/privacidad')->assertSee('Ley 1581 de 2012');
    }

    public function test_login_enlaza_al_registro(): void
    {
        $this->get('/login')->assertSee('¿Tu empresa aún no tiene cuenta? Regístrala')
            ->assertSee(route('register'));
    }
}
