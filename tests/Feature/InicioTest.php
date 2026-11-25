<?php

namespace Tests\Feature;

use App\Enums\Rol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class InicioTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    public function test_invitado_es_redirigido_al_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_usuario_autenticado_es_redirigido_al_dashboard(): void
    {
        $org = $this->organizacionActiva();
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($abogado)->get('/')->assertRedirect('/dashboard');
    }

    public function test_login_muestra_procesalia_y_no_laravel(): void
    {
        config(['app.name' => 'ProcesalIA']);

        $this->get('/login')->assertOk()
            ->assertSee('ProcesalIA')
            ->assertDontSee('Laravel');
    }
}
