<?php

namespace Tests\Feature\Organizaciones;

use App\Enums\Rol;
use App\Models\Auditoria;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditarOrganizacionTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        return User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);
    }

    private function organizacion(array $extra = []): Organizacion
    {
        $org = Organizacion::create(['nombre' => 'Bufete Sintético', 'origen' => 'superadmin'] + $extra);
        $org->forceFill(['estado' => 'activa'])->save();

        return $org->refresh();
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'nombre' => 'Bufete Sintético',
            'facturacion_nombre' => 'Bufete Sintético SAS',
            'tipo_identificacion' => 'NIT',
            'numero_identificacion' => '900123456-8',
            'correo_facturacion' => 'facturas@bufete.test',
        ], $extra);
    }

    public static function rolesNoSuperadmin(): array
    {
        return array_map(fn (Rol $r) => [$r], array_values(array_filter(Rol::cases(), fn (Rol $r) => $r !== Rol::Superadmin)));
    }

    #[DataProvider('rolesNoSuperadmin')]
    public function test_otros_roles_no_pueden_editar(Rol $rol): void
    {
        $org = $this->organizacion();
        $user = User::factory()->create(['rol' => $rol, 'organizacion_id' => $rol->esDePlataforma() ? null : $org->id]);

        $this->actingAs($user)->get("/plataforma/organizaciones/{$org->id}/editar")->assertForbidden();
        $this->actingAs($user)->put("/plataforma/organizaciones/{$org->id}", $this->datos(['nombre' => 'Hackeada']))->assertForbidden();

        $this->assertSame('Bufete Sintético', $org->refresh()->nombre);
    }

    public function test_invitado_es_redirigido_al_login(): void
    {
        $org = $this->organizacion();

        $this->get("/plataforma/organizaciones/{$org->id}/editar")->assertRedirect('/login');
        $this->put("/plataforma/organizaciones/{$org->id}", $this->datos())->assertRedirect('/login');
    }

    public function test_superadmin_ve_el_formulario(): void
    {
        $org = $this->organizacion(['numero_identificacion' => '900123456', 'tipo_identificacion' => 'NIT']);

        $this->actingAs($this->superadmin())->get("/plataforma/organizaciones/{$org->id}/editar")
            ->assertOk()
            ->assertSeeInOrder(['Organización', 'Datos de facturación', 'Obligatorios', 'Opcionales', 'Persona que recibe las facturas'])
            ->assertSee('Cédula de extranjería')
            ->assertSee('value="900123456"', false);
    }

    public function test_superadmin_actualiza_todos_los_campos(): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos([
            'nombre' => 'Bufete Renombrado',
            'facturacion_direccion' => 'Calle 1 # 2-3',
            'facturacion_ciudad' => 'Medellín',
            'facturacion_telefono' => '6040000000',
            'contacto_facturacion_nombre' => 'Carla Contadora',
            'contacto_facturacion_telefono' => '3000000000',
            'contacto_facturacion_correo' => 'carla@bufete.test',
        ]))->assertRedirect("/plataforma/organizaciones/{$org->id}/editar")
            ->assertSessionHas('status', 'Datos de la organización actualizados.');

        $org->refresh();
        $this->assertSame('Bufete Renombrado', $org->nombre);
        $this->assertSame('Bufete Sintético SAS', $org->facturacion_nombre);
        $this->assertSame(\App\Enums\TipoIdentificacion::NIT, $org->tipo_identificacion);
        $this->assertSame('900123456-8', $org->numero_identificacion);
        $this->assertSame('facturas@bufete.test', $org->correo_facturacion);
        $this->assertSame('Calle 1 # 2-3', $org->facturacion_direccion);
        $this->assertSame('Medellín', $org->facturacion_ciudad);
        $this->assertSame('6040000000', $org->facturacion_telefono);
        $this->assertSame('Carla Contadora', $org->contacto_facturacion_nombre);
        $this->assertSame('3000000000', $org->contacto_facturacion_telefono);
        $this->assertSame('carla@bufete.test', $org->contacto_facturacion_correo);
    }

    public function test_el_mensaje_se_muestra_tras_guardar(): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->followingRedirects()
            ->put("/plataforma/organizaciones/{$org->id}", $this->datos())
            ->assertSee('Datos de la organización actualizados.');
    }

    public function test_vaciar_un_opcional_lo_deja_en_null(): void
    {
        $org = $this->organizacion(['facturacion_ciudad' => 'Cali']);

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos(['facturacion_ciudad' => '']))
            ->assertSessionHasNoErrors();

        $this->assertNull($org->refresh()->facturacion_ciudad);
    }

    public static function obligatorios(): array
    {
        return [['nombre'], ['facturacion_nombre'], ['tipo_identificacion'], ['numero_identificacion'], ['correo_facturacion']];
    }

    #[DataProvider('obligatorios')]
    public function test_campo_obligatorio(string $campo): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos([$campo => '']))
            ->assertSessionHasErrors($campo);

        $this->assertSame(0, Auditoria::where('accion', 'organizacion.actualizada')->count());
    }

    public static function invalidos(): array
    {
        return [
            'tipo desconocido' => [['tipo_identificacion' => 'RUT'], 'tipo_identificacion'],
            'NIT corto' => [['numero_identificacion' => '12345678'], 'numero_identificacion'],
            'NIT con DV incorrecto' => [['numero_identificacion' => '900.123.456-7'], 'numero_identificacion'],
            'CC con letras' => [['tipo_identificacion' => 'CC', 'numero_identificacion' => '12AB45'], 'numero_identificacion'],
            'CC corta' => [['tipo_identificacion' => 'CC', 'numero_identificacion' => '1234'], 'numero_identificacion'],
            'correo de facturación' => [['correo_facturacion' => 'no-es-correo'], 'correo_facturacion'],
            'correo del contacto' => [['contacto_facturacion_correo' => 'tampoco'], 'contacto_facturacion_correo'],
            'nombre largo' => [['nombre' => str_repeat('a', 256)], 'nombre'],
            'ciudad larga' => [['facturacion_ciudad' => str_repeat('a', 101)], 'facturacion_ciudad'],
            'teléfono largo' => [['facturacion_telefono' => str_repeat('1', 31)], 'facturacion_telefono'],
            'número de más de 30' => [['tipo_identificacion' => 'PA', 'numero_identificacion' => str_repeat('A', 31)], 'numero_identificacion'],
            'NIT sin DV' => [['numero_identificacion' => '9001234567'], 'numero_identificacion'],
            'NIT sin guion aunque cuadre' => [['numero_identificacion' => '9001234568'], 'numero_identificacion'],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_valores_invalidos(array $cambios, string $campo): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos($cambios))
            ->assertSessionHasErrors($campo);
    }

    public function test_mensaje_de_dv_incorrecto_en_espanol(): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos(['numero_identificacion' => '900123456-7']))
            ->assertSessionHasErrors(['numero_identificacion' => 'El dígito de verificación del NIT no es correcto (debería ser 8).']);
    }

    public static function normalizaciones(): array
    {
        return [
            'NIT con puntos y DV' => ['NIT', '900.123.456-8', '900123456-8'],
            'NIT con espacios y DV' => ['NIT', ' 900 123 456 - 8 ', '900123456-8'],
            'pasaporte en minúsculas' => ['PA', 'ax-1234', 'AX-1234'],
            'CC con puntos' => ['CC', '1.020.304.050', '1020304050'],
            'pasaporte' => ['PA', 'AX-1234', 'AX-1234'],
        ];
    }

    #[DataProvider('normalizaciones')]
    public function test_normaliza_el_numero(string $tipo, string $entrada, string $guardado): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos([
            'tipo_identificacion' => $tipo, 'numero_identificacion' => $entrada,
        ]))->assertSessionHasNoErrors();

        $this->assertSame($guardado, $org->refresh()->numero_identificacion);
    }

    public function test_auditoria_solo_con_campos_cambiados(): void
    {
        $org = $this->organizacion([
            'facturacion_nombre' => 'Bufete Sintético SAS', 'tipo_identificacion' => 'NIT',
            'numero_identificacion' => '900123456', 'correo_facturacion' => 'viejo@bufete.test',
        ]);
        $super = $this->superadmin();

        $this->actingAs($super)->put("/plataforma/organizaciones/{$org->id}", $this->datos([
            'numero_identificacion' => '900.123.456-8',
            'correo_facturacion' => 'facturas@bufete.test',
            'facturacion_ciudad' => 'Bogotá',
        ]))->assertSessionHasNoErrors();

        $filas = Auditoria::where('accion', 'organizacion.actualizada')->get();
        $this->assertCount(1, $filas);
        $fila = $filas->first();
        $this->assertSame($super->id, $fila->user_id);
        $this->assertSame($org->id, $fila->organizacion_id);
        $this->assertSame(Organizacion::class, $fila->entidad_tipo);
        $this->assertSame($org->id, $fila->entidad_id);
        $this->assertEquals([
            'numero_identificacion' => '900123456', 'correo_facturacion' => 'viejo@bufete.test', 'facturacion_ciudad' => null,
        ], $fila->antes);
        $this->assertEquals([
            'numero_identificacion' => '900123456-8', 'correo_facturacion' => 'facturas@bufete.test', 'facturacion_ciudad' => 'Bogotá',
        ], $fila->despues);
    }

    public function test_sin_cambios_no_audita(): void
    {
        $org = $this->organizacion([
            'facturacion_nombre' => 'Bufete Sintético SAS', 'tipo_identificacion' => 'NIT',
            'numero_identificacion' => '900123456-8', 'correo_facturacion' => 'facturas@bufete.test',
        ]);

        // Mismo número escrito con puntos: tras normalizar no hay cambio.
        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos([
            'numero_identificacion' => '900.123.456-8', 'facturacion_ciudad' => '',
        ]))->assertSessionHas('status', 'Datos de la organización actualizados.');

        $this->assertSame(0, Auditoria::where('accion', 'organizacion.actualizada')->count());
    }

    public function test_no_cambia_estado_origen_ni_aprobacion_aunque_se_envien(): void
    {
        $org = $this->organizacion();
        $otro = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos([
            'estado' => 'suspendida', 'origen' => 'registro', 'aprobada_por' => $otro->id,
        ]))->assertSessionHasNoErrors();

        $org->refresh();
        $this->assertSame('activa', $org->estado->value);
        $this->assertSame('superadmin', $org->origen);
        $this->assertNull($org->aprobada_por);
    }

    public function test_mensaje_de_nit_sin_dv(): void
    {
        $org = $this->organizacion();

        $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos(['numero_identificacion' => '900123455']))
            ->assertSessionHasErrors(['numero_identificacion' => 'Escribe el NIT con su dígito de verificación separado por guion, por ejemplo 900123456-8.']);
    }

    public function test_organizacion_inexistente_da_404(): void
    {
        $this->actingAs($this->superadmin())->get('/plataforma/organizaciones/999999/editar')->assertNotFound();
    }

    public function test_indice_muestra_identificacion_y_enlace_editar(): void
    {
        $con = $this->organizacion([
            'tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456-8', 'correo_facturacion' => 'f@bufete.test',
        ]);
        $sin = Organizacion::create(['nombre' => 'Sin Datos', 'origen' => 'registro']);

        $this->actingAs($this->superadmin())->get('/plataforma/organizaciones')
            ->assertOk()
            ->assertSee('NIT 900123456-8')
            ->assertSee('Sin datos de facturación')
            ->assertDontSee('Revisar identificación')
            ->assertSee(route('plataforma.organizaciones.edit', $con), false)
            ->assertSee(route('plataforma.organizaciones.edit', $sin), false);
    }

    public static function minimosIncompletos(): array
    {
        return [
            'sin nombre de facturación' => [['facturacion_nombre' => null]],
            'sin tipo ni número' => [['tipo_identificacion' => null, 'numero_identificacion' => null]],
            'sin número' => [['numero_identificacion' => null]],
            'sin correo' => [['correo_facturacion' => null]],
        ];
    }

    #[DataProvider('minimosIncompletos')]
    public function test_indice_sin_datos_si_falta_un_minimo(array $faltante): void
    {
        $org = $this->organizacion([
            'tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456-8', 'correo_facturacion' => 'f@bufete.test',
        ]);
        $org->forceFill($faltante)->save();

        $this->actingAs($this->superadmin())->get('/plataforma/organizaciones')
            ->assertSee('Sin datos de facturación')
            ->assertDontSee('NIT 900123456-8');
    }

    public function test_indice_pide_revisar_numero_sin_tipo(): void
    {
        // Así queda un nit antiguo que no pasó la validación en la migración.
        $org = $this->organizacion(['correo_facturacion' => 'f@bufete.test']);
        $org->forceFill(['numero_identificacion' => '900-ABC', 'tipo_identificacion' => null])->save();

        $this->actingAs($this->superadmin())->get('/plataforma/organizaciones')
            ->assertSee('Revisar identificación')
            ->assertDontSee('Sin datos de facturación');

        $this->actingAs($this->superadmin())->get("/plataforma/organizaciones/{$org->id}/editar")
            ->assertOk()->assertSee('value="900-ABC"', false);
    }

    public function test_nueva_organizacion_toma_el_nombre_como_nombre_de_facturacion(): void
    {
        $org = Organizacion::create(['nombre' => 'Bufete Nuevo', 'origen' => 'registro']);

        $this->assertSame('Bufete Nuevo', $org->refresh()->facturacion_nombre);
    }

    public function test_formulario_vacio_muestra_mensajes_en_espanol(): void
    {
        $org = $this->organizacion();
        $vacio = array_fill_keys(['nombre', 'facturacion_nombre', 'tipo_identificacion', 'numero_identificacion', 'correo_facturacion'], '');

        $this->actingAs($this->superadmin())->from("/plataforma/organizaciones/{$org->id}/editar")->followingRedirects()
            ->put("/plataforma/organizaciones/{$org->id}", $vacio)
            ->assertSee('El nombre de la organización es obligatorio.')
            ->assertSee('El nombre o razón social de facturación es obligatorio.')
            ->assertSee('El tipo de identificación es obligatorio.')
            ->assertSee('El número de identificación es obligatorio.')
            ->assertSee('El correo de facturación es obligatorio.')
            ->assertDontSee('field is required')
            ->assertDontSee('The ');
    }

    public function test_otros_mensajes_en_espanol(): void
    {
        $org = $this->organizacion();

        $r = $this->actingAs($this->superadmin())->put("/plataforma/organizaciones/{$org->id}", $this->datos([
            'tipo_identificacion' => 'RUT',
            'correo_facturacion' => 'malo',
            'contacto_facturacion_correo' => 'malo',
            'facturacion_ciudad' => str_repeat('a', 101),
        ]));

        $r->assertSessionHasErrors([
            'tipo_identificacion' => 'Selecciona un tipo de identificación válido.',
            'correo_facturacion' => 'Escribe un correo electrónico válido.',
            'contacto_facturacion_correo' => 'Escribe un correo electrónico válido.',
            'facturacion_ciudad' => 'Máximo 100 caracteres.',
        ]);
        foreach (session('errors')->all() as $m) {
            $this->assertStringNotContainsString('The ', $m);
        }
    }
}
