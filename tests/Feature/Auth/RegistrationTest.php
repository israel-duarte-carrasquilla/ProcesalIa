<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'organizacion' => 'Organización de Prueba',
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'una-clave-larga-123',
            'password_confirmation' => 'una-clave-larga-123',
            'acepta_terminos' => '1',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('cuenta.estado', absolute: false));
    }

    public function test_registration_is_throttled(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->post('/register', ['email' => 'no-valido'])->assertStatus(302);
        }

        $this->post('/register', ['email' => 'no-valido'])->assertStatus(429);
    }
}
