<?php

namespace Tests\Feature\Organizaciones;

use App\Enums\Rol;
use App\Enums\TipoIdentificacion;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CrearOrganizacionFacturacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function crear(array $extra = [])
    {
        $super = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);

        return $this->actingAs($super)->post('/plataforma/organizaciones', array_merge([
            'organizacion' => 'Bufete Tres', 'name' => 'Beto Admin', 'email' => 'beto@tres.test',
        ], $extra));
    }

    public function test_sin_datos_de_facturacion_sigue_funcionando(): void
    {
        $this->crear()->assertRedirect('/plataforma/organizaciones')->assertSessionHasNoErrors();

        $org = Organizacion::where('nombre', 'Bufete Tres')->first();
        $this->assertNull($org->tipo_identificacion);
        $this->assertNull($org->numero_identificacion);
        $this->assertNull($org->correo_facturacion);
        $this->assertSame('Bufete Tres', $org->facturacion_nombre);
    }

    public function test_guarda_y_normaliza_los_datos_minimos(): void
    {
        $this->crear([
            'tipo_identificacion' => 'NIT', 'numero_identificacion' => '800.197.268-4', 'correo_facturacion' => 'facturas@tres.test',
        ])->assertSessionHasNoErrors();

        $org = Organizacion::where('nombre', 'Bufete Tres')->first();
        $this->assertSame(TipoIdentificacion::NIT, $org->tipo_identificacion);
        $this->assertSame('800197268-4', $org->numero_identificacion);
        $this->assertSame('facturas@tres.test', $org->correo_facturacion);
    }

    public function test_aplica_las_mismas_reglas_cuando_vienen(): void
    {
        $this->crear(['tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456-7'])
            ->assertSessionHasErrors(['numero_identificacion' => 'El dígito de verificación del NIT no es correcto (debería ser 8).']);
        $this->crear(['tipo_identificacion' => 'CC', 'numero_identificacion' => '12'])->assertSessionHasErrors('numero_identificacion');
        $this->crear(['tipo_identificacion' => 'XX', 'numero_identificacion' => '123'])->assertSessionHasErrors('tipo_identificacion');
        $this->crear(['correo_facturacion' => 'malo'])->assertSessionHasErrors('correo_facturacion');

        $this->assertSame(0, Organizacion::where('nombre', 'Bufete Tres')->count());
    }

    public function test_tipo_y_numero_van_juntos(): void
    {
        $this->crear(['numero_identificacion' => '900123456'])->assertSessionHasErrors('tipo_identificacion');
        $this->crear(['tipo_identificacion' => 'NIT'])->assertSessionHasErrors('numero_identificacion');
    }

    public function test_formulario_vacio_muestra_mensajes_en_espanol(): void
    {
        $super = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);

        $this->actingAs($super)->from('/plataforma/organizaciones/crear')->followingRedirects()
            ->post('/plataforma/organizaciones', ['organizacion' => '', 'name' => '', 'email' => '', 'numero_identificacion' => '900123456'])
            ->assertSee('El nombre de la organización es obligatorio.')
            ->assertSee('El nombre del administrador es obligatorio.')
            ->assertSee('El correo del administrador es obligatorio.')
            ->assertSee('Indica también el tipo de identificación.')
            ->assertDontSee('field is required')
            ->assertDontSee('The ');
    }

    public function test_correo_en_mayusculas_y_tipo_invalido_en_espanol(): void
    {
        $this->crear(['email' => 'Beto@Tres.test', 'tipo_identificacion' => 'XX', 'numero_identificacion' => '123', 'correo_facturacion' => 'x'])
            ->assertSessionHasErrors([
                'email' => 'Escribe el correo en minúsculas.',
                'tipo_identificacion' => 'Selecciona un tipo de identificación válido.',
                'correo_facturacion' => 'Escribe un correo electrónico válido.',
            ]);
    }
}
