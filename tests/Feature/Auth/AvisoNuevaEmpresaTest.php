<?php

namespace Tests\Feature\Auth;

use App\Enums\Rol;
use App\Models\User;
use App\Notifications\NuevaEmpresaPendiente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AvisoNuevaEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(bool $activo = true): User
    {
        $u = User::factory()->create();
        $u->forceFill(['rol' => Rol::Superadmin, 'desactivado_at' => $activo ? null : now()])->save();

        return $u;
    }

    private function registrar(): void
    {
        $this->post('/register', [
            'organizacion' => 'Bufete Nuevo', 'name' => 'Luis Gómez', 'email' => 'luis@nuevo.test',
            'password' => 'una-clave-larga-123', 'password_confirmation' => 'una-clave-larga-123', 'acepta_terminos' => '1',
        ]);
    }

    public function test_avisa_solo_a_superadmins_activos(): void
    {
        Notification::fake();
        $activo = $this->superadmin();
        $inactivo = $this->superadmin(false);

        $this->registrar();

        Notification::assertSentTo($activo, NuevaEmpresaPendiente::class, function ($n, $canales) use ($activo) {
            $m = $n->toMail($activo);
            return $m->subject === 'Nueva empresa pendiente de aprobación'
                && str_contains(implode(' ', $m->introLines), 'Bufete Nuevo')
                && str_contains(implode(' ', $m->introLines), 'luis@nuevo.test')
                && str_contains($m->actionUrl, '/plataforma/organizaciones');
        });
        Notification::assertNotSentTo($inactivo, NuevaEmpresaPendiente::class);
    }

    public function test_falla_del_aviso_no_bloquea_el_registro(): void
    {
        $this->superadmin();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp'));

        $this->registrar();

        $this->assertAuthenticated();
        $this->assertDatabaseHas('organizaciones', ['nombre' => 'Bufete Nuevo']);
    }
}
