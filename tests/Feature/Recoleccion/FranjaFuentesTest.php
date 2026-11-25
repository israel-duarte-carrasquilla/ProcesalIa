<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\IncidenteFuente;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class FranjaFuentesTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function usuario(): User
    {
        $org = $this->organizacionActiva();

        return $this->usuarioDe($org, Rol::Abogado);
    }

    public function test_sin_incidentes_no_hay_franja(): void
    {
        $this->actingAs($this->usuario())->get('/dashboard')->assertOk()->assertDontSee('no responde desde');
    }

    public function test_incidente_abierto_hoy_muestra_la_hora_de_bogota(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 14:00', 'America/Bogota')->utc());
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => Carbon::parse('2026-11-25 10:42', 'America/Bogota')->utc()]);

        $this->actingAs($this->usuario())->get('/dashboard')
            ->assertOk()
            ->assertSee('La Consulta de Procesos no responde desde las 10:42')
            ->assertSee('Rama Judicial')
            ->assertDontSee('Publicaciones Procesales no responde');
    }

    public function test_incidente_de_otro_dia_agrega_la_fecha(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00', 'America/Bogota')->utc());
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => Carbon::parse('2026-11-24 22:05', 'America/Bogota')->utc()]);

        $this->actingAs($this->usuario())->get('/dashboard')
            ->assertSee('Las Publicaciones Procesales no responden desde el 24/11/2026 a las 22:05');
    }

    public function test_incidente_cerrado_no_muestra_franja(): void
    {
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subHour(), 'fin_at' => now(), 'duracion_segundos' => 3600]);

        $this->actingAs($this->usuario())->get('/dashboard')->assertDontSee('no responde desde');
    }

    public function test_la_consulta_se_guarda_en_cache(): void
    {
        $u = $this->usuario();
        $this->actingAs($u)->get('/dashboard');

        DB::enableQueryLog();
        $this->actingAs($u)->get('/dashboard');
        $consultas = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'incidentes_fuente'));

        $this->assertCount(0, $consultas);
    }
}
