<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Caso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Ninguna publicación queda oculta por el tope de la ficha; acceso a las vistas paginadas. Datos sintéticos. */
class FichaPublicacionesTest extends TestCase
{
    use CreaEscenarios, EscenarioFicha, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFicha();
    }

    /** 51 publicaciones; la 001 es la más antigua (queda de última). */
    private function sembrar51(bool $sinAsignar): void
    {
        $base = Carbon::parse('2026-05-01 13:00:00', 'UTC');
        for ($n = 1; $n <= 51; $n++) {
            $this->publicacion($sinAsignar ? null : $this->propia, sprintf('Publicacion numero %03d', $n), [
                'subida_at' => $base->copy()->addHours($n),
            ]);
        }
    }

    private function rutaInstancia(): string
    {
        return "/casos/{$this->seg->id}/instancias/{$this->propia->id}";
    }

    private function rutaSinAsignar(): string
    {
        return "/casos/{$this->seg->id}/publicaciones-sin-asignar";
    }

    public function test_ficha_muestra_total_y_enlace_cuando_hay_mas_de_50_publicaciones_de_la_instancia(): void
    {
        $this->sembrar51(false);

        $this->ver()->assertOk()
            ->assertSee('Publicacion numero 051')
            ->assertDontSee('Publicacion numero 001')
            ->assertSee('Ver todas (51)')
            ->assertSee('href="'.route('casos.instancias.show', [$this->seg, $this->propia]).'#publicaciones"', false);
    }

    public function test_pagina_de_la_instancia_pagina_publicaciones_de_a_50(): void
    {
        $this->sembrar51(false);

        $p1 = $this->actingAs($this->admin)->get($this->rutaInstancia())->assertOk()
            ->assertSee('Publicacion numero 051')
            ->assertDontSee('Publicacion numero 001');
        $this->assertSame(50, substr_count($p1->getContent(), 'data-publicacion='));
        $this->assertStringContainsString('pub_page=2', $p1->getContent());

        $p2 = $this->actingAs($this->admin)->get($this->rutaInstancia().'?pub_page=2')->assertOk()
            ->assertSee('Publicacion numero 001')
            ->assertDontSee('Publicacion numero 051');
        $this->assertSame(1, substr_count($p2->getContent(), 'data-publicacion='));
    }

    public function test_pagina_de_la_instancia_no_muestra_publicaciones_de_otras_instancias(): void
    {
        $this->publicacion($this->propia, 'PDF propio');
        $this->publicacion($this->ajena, 'PDF de la otra terminacion');
        $this->publicacion(null, 'PDF sin asignar');

        $this->actingAs($this->admin)->get($this->rutaInstancia())->assertOk()
            ->assertSee('PDF propio')
            ->assertDontSee('PDF de la otra terminacion')
            ->assertDontSee('PDF sin asignar');
    }

    public function test_sin_asignar_con_mas_de_50_muestra_total_y_enlace(): void
    {
        $this->sembrar51(true);

        $this->ver()->assertOk()
            ->assertSee('Publicacion numero 051')
            ->assertDontSee('Publicacion numero 001')
            ->assertSee('Ver todas (51)')
            ->assertSee('href="'.route('casos.publicaciones.sin-asignar', $this->seg).'"', false);
    }

    public function test_vista_sin_asignar_pagina_de_a_50(): void
    {
        $this->sembrar51(true);

        $p1 = $this->actingAs($this->admin)->get($this->rutaSinAsignar())->assertOk()
            ->assertSee('Publicacion numero 051')
            ->assertDontSee('Publicacion numero 001');
        $this->assertSame(50, substr_count($p1->getContent(), 'data-publicacion='));

        $this->actingAs($this->admin)->get($this->rutaSinAsignar().'?page=2')->assertOk()
            ->assertSee('Publicacion numero 001')
            ->assertDontSee('Publicacion numero 051');
    }

    public function test_vista_sin_asignar_solo_filas_de_este_caso_sin_instancia(): void
    {
        $otroCaso = Caso::create(['radicado_base' => '050013103002202400009']);
        $this->publicacion(null, 'PDF sin asignar del caso');
        $this->publicacion($this->propia, 'PDF asignado a la seguida');
        $this->publicacion($this->ajena, 'PDF de la otra terminacion');
        $this->publicacion(null, 'PDF de otro caso', [], $otroCaso->id);

        $this->actingAs($this->admin)->get($this->rutaSinAsignar())->assertOk()
            ->assertSee('PDF sin asignar del caso')
            ->assertDontSee('PDF asignado a la seguida')
            ->assertDontSee('PDF de la otra terminacion')
            ->assertDontSee('PDF de otro caso');
    }

    public function test_sin_asignar_otra_organizacion_y_abogado_no_asignado_reciben_404(): void
    {
        $this->publicacion(null, 'PDF sin asignar del caso');
        $intruso = $this->usuarioDe($this->organizacionActiva('Otra'), Rol::AdminOrganizacion);
        $abogado = $this->usuarioDe($this->org, Rol::Abogado);

        $this->actingAs($intruso)->get($this->rutaSinAsignar())->assertNotFound();
        $this->actingAs($abogado)->get($this->rutaSinAsignar())->assertNotFound();

        $this->seg->asignados()->attach($abogado->id);
        $this->actingAs($abogado)->get($this->rutaSinAsignar())->assertOk()->assertSee('PDF sin asignar del caso');
    }

    public function test_usuario_desactivado_no_entra(): void
    {
        $this->publicacion(null, 'PDF sin asignar del caso');
        $this->admin->forceFill(['desactivado_at' => now()])->save();

        foreach ([$this->rutaInstancia(), $this->rutaSinAsignar()] as $ruta) {
            $this->actingAs($this->admin)->get($ruta)
                ->assertRedirect(route('login'))
                ->assertDontSee('JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA')
                ->assertDontSee('PDF sin asignar del caso');
            $this->assertGuest();
        }
    }

    public function test_usuario_de_organizacion_suspendida_no_entra(): void
    {
        $this->publicacion(null, 'PDF sin asignar del caso');
        $this->org->forceFill(['estado' => EstadoOrganizacion::Suspendida])->save();

        foreach ([$this->rutaInstancia(), $this->rutaSinAsignar()] as $ruta) {
            $this->actingAs($this->admin->fresh())->get($ruta)
                ->assertRedirect(route('cuenta.estado'))
                ->assertDontSee('JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA')
                ->assertDontSee('PDF sin asignar del caso');
        }
    }
}
