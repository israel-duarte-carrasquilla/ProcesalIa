<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\Seguimiento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Última revisión, última novedad y último aviso en la ficha y en la lista. Datos sintéticos. */
class FichaFechasTest extends TestCase
{
    use CreaEscenarios, EscenarioFicha, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFicha();
        config(['app.display_timezone' => 'America/Bogota']);
    }

    private function fechasDelCaso(): void
    {
        // UTC; en Bogotá (UTC-5): 08:00, 07:30, 09:15 y 06:45.
        $this->seg->caso->forceFill([
            'ultima_revision_at' => '2026-05-18 14:15:00',
            'ultima_revision_cpnu_at' => '2026-05-18 13:00:00',
            'ultima_revision_portal_at' => '2026-05-18 14:15:00',
            'ultima_novedad_at' => '2026-05-18 11:45:00',
        ])->save();
    }

    public function test_ficha_muestra_las_fechas_en_hora_de_bogota(): void
    {
        $this->fechasDelCaso();
        $this->seg->forceFill(['ultima_novedad_reportada_at' => '2026-05-18 15:05:00'])->save();

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Última revisión', '18/05/2026 09:15', 'Consulta de Procesos', '18/05/2026 08:00', 'Publicaciones Procesales', '18/05/2026 09:15'])
            ->assertSeeInOrder(['Última novedad', '18/05/2026 06:45'])
            ->assertSeeInOrder(['Último aviso al cliente', '18/05/2026 10:05'])
            ->assertDontSee('Sin avisos enviados todavía');
    }

    public function test_ficha_sin_avisos_ni_revisiones(): void
    {
        $this->ver()->assertOk()
            ->assertSee('Último aviso al cliente')
            ->assertSee('Sin avisos enviados todavía')
            ->assertSee('Sin revisiones todavía')
            ->assertSee('Sin novedades todavía');
    }

    public function test_ficha_nunca_muestra_el_aviso_de_otra_organizacion(): void
    {
        $otra = $this->organizacionActiva('Otra');
        $suyo = $this->seguir($otra, $this->usuarioDe($otra, Rol::AdminOrganizacion), self::SEGUIDO);
        $this->assertSame($this->seg->caso_id, $suyo->caso_id);
        Seguimiento::sinAislamiento()->whereKey($suyo->id)->update(['ultima_novedad_reportada_at' => '2026-05-18 15:05:00']);

        $this->ver()->assertOk()
            ->assertSee('Sin avisos enviados todavía')
            ->assertDontSee('18/05/2026 10:05');
    }

    public function test_lista_muestra_ultima_revision_y_ultima_novedad(): void
    {
        $this->fechasDelCaso();

        $this->actingAs($this->admin)->get('/casos')->assertOk()
            ->assertSeeInOrder(['Última revisión', 'Última novedad'])
            ->assertSeeInOrder([$this->seg->caso->radicado_base, '18/05/2026 09:15', '18/05/2026 06:45']);
    }

    public function test_lista_sin_fechas_muestra_guion(): void
    {
        $this->actingAs($this->admin)->get('/casos')->assertOk()
            ->assertSee('Última revisión')
            ->assertSee('Última novedad')
            ->assertDontSee('/2026 ');
    }
}
