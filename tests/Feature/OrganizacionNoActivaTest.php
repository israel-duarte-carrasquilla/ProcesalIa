<?php

namespace Tests\Feature;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Seguimiento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class OrganizacionNoActivaTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    public static function estados(): array
    {
        return [
            'pendiente_aprobacion' => [EstadoOrganizacion::PendienteAprobacion],
            'suspendida' => [EstadoOrganizacion::Suspendida],
        ];
    }

    private function adminDeOrganizacionEn(EstadoOrganizacion $estado)
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $org->forceFill(['estado' => $estado])->save();

        return $admin->refresh();
    }

    #[DataProvider('estados')]
    public function test_listado_de_casos_redirige_a_estado(EstadoOrganizacion $estado): void
    {
        $admin = $this->adminDeOrganizacionEn($estado);

        $this->actingAs($admin)->get('/casos')->assertRedirect(route('cuenta.estado'));
    }

    #[DataProvider('estados')]
    public function test_crear_caso_redirige_y_no_crea_seguimiento(EstadoOrganizacion $estado): void
    {
        $admin = $this->adminDeOrganizacionEn($estado);

        $this->actingAs($admin)->post('/casos', ['radicado' => '05001310300120240000100'])
            ->assertRedirect(route('cuenta.estado'));

        $this->assertSame(0, Seguimiento::sinAislamiento()->count());
    }

    #[DataProvider('estados')]
    public function test_importacion_redirige_y_no_crea_seguimiento(EstadoOrganizacion $estado): void
    {
        $admin = $this->adminDeOrganizacionEn($estado);
        $csv = "radicado\n05001310300120240000100\n";

        $this->actingAs($admin)->post('/importacion', ['archivo' => UploadedFile::fake()->createWithContent('c.csv', $csv)])
            ->assertRedirect(route('cuenta.estado'));

        $this->assertSame(0, Seguimiento::sinAislamiento()->count());
    }
}
