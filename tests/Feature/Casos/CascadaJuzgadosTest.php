<?php

namespace Tests\Feature\Casos;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\CatalogoDespacho;
use App\Models\Instancia;
use App\Models\User;
use App\Presentacion\OpcionesJuzgados;
use App\Recoleccion\EnriquecedorCatalogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Listas en cascada del registro de casos (Plan 2c, Task 9): departamento → municipio → entidad
 * → especialidad → despacho, desde catalogo_despachos activo. Datos sintéticos.
 */
class CascadaJuzgadosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->usuarioDe($this->organizacionActiva(), Rol::AdminOrganizacion);
        // Antioquia / Medellín: circuito (31) civil (03) y municipal (40) civil (03).
        $this->despacho('050013103001', 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLÍN', ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'entidad' => 'JUZGADO DE CIRCUITO', 'especialidad' => 'CIVIL']);
        $this->despacho('050013103002', 'JUZGADO 002 CIVIL DEL CIRCUITO DE MEDELLÍN', ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'entidad' => 'JUZGADO DE CIRCUITO', 'especialidad' => 'CIVIL']);
        $this->despacho('050013110004', 'JUZGADO 004 DE FAMILIA DE MEDELLÍN', ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'entidad' => 'JUZGADO DE CIRCUITO', 'especialidad' => 'FAMILIA']);
        $this->despacho('050014003007', 'JUZGADO 007 CIVIL MUNICIPAL DE MEDELLÍN', ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'CIVIL']);
        // Envigado sin nombre de municipio: se deriva del nombre del despacho.
        $this->despacho('052664003001', 'JUZGADO 001 CIVIL MUNICIPAL DE ENVIGADO', ['departamento' => 'ANTIOQUIA', 'entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'CIVIL']);
        // Atlántico sin nombre de departamento: se muestra el código.
        $this->despacho('080013110009', 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA', ['municipio' => 'BARRANQUILLA', 'entidad' => 'JUZGADO DE CIRCUITO', 'especialidad' => 'FAMILIA']);
        // Inactivos: nunca aparecen (ni su departamento entero).
        $this->despacho('050013103099', 'JUZGADO 099 CIVIL DEL CIRCUITO DE MEDELLÍN', ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN', 'activo' => false]);
        $this->despacho('190013103001', 'JUZGADO 001 CIVIL DEL CIRCUITO DE POPAYÁN', ['departamento' => 'CAUCA', 'municipio' => 'POPAYÁN', 'activo' => false]);
    }

    private function despacho(string $codigo, string $nombre, array $datos = []): void
    {
        CatalogoDespacho::create(['codigo' => $codigo, 'nombre' => $nombre, 'fuente' => 'portal', 'activo' => true,
            ...CatalogoDespacho::columnasDeCodigo($codigo), ...$datos]);
    }

    private function opciones(string $nivel, array $filtros = []): array
    {
        return $this->actingAs($this->admin)->getJson(route('casos.juzgados.'.$nivel, $filtros))->assertOk()->json('opciones');
    }

    public function test_departamentos_activos_con_nombre_o_codigo(): void
    {
        $this->assertSame([
            ['codigo' => '05', 'nombre' => 'ANTIOQUIA'],
            ['codigo' => '08', 'nombre' => 'Departamento 08'],
        ], $this->opciones('departamentos'));
    }

    public function test_municipios_del_departamento_con_nombre_derivado(): void
    {
        $this->assertSame([
            ['codigo' => '266', 'nombre' => 'ENVIGADO'],
            ['codigo' => '001', 'nombre' => 'MEDELLÍN'],
        ], $this->opciones('municipios', ['departamento' => '05']));
        $this->assertSame([['codigo' => '001', 'nombre' => 'BARRANQUILLA']], $this->opciones('municipios', ['departamento' => '08']));
    }

    public function test_entidades_y_especialidades_filtradas_por_el_nivel_anterior(): void
    {
        $this->assertSame([
            ['codigo' => '31', 'nombre' => 'JUZGADO DE CIRCUITO'],
            ['codigo' => '40', 'nombre' => 'JUZGADO MUNICIPAL'],
        ], $this->opciones('entidades', ['departamento' => '05', 'municipio' => '001']));
        $this->assertSame([['codigo' => '40', 'nombre' => 'JUZGADO MUNICIPAL']], $this->opciones('entidades', ['departamento' => '05', 'municipio' => '266']));

        $this->assertSame([
            ['codigo' => '03', 'nombre' => 'CIVIL'],
            ['codigo' => '10', 'nombre' => 'FAMILIA'],
        ], $this->opciones('especialidades', ['departamento' => '05', 'municipio' => '001', 'entidad' => '31']));
        $this->assertSame([['codigo' => '03', 'nombre' => 'CIVIL']], $this->opciones('especialidades', ['departamento' => '05', 'municipio' => '001', 'entidad' => '40']));
    }

    public function test_despachos_filtrados_sin_inactivos(): void
    {
        $this->assertSame([
            ['codigo' => '050013103001', 'nombre' => 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLÍN'],
            ['codigo' => '050013103002', 'nombre' => 'JUZGADO 002 CIVIL DEL CIRCUITO DE MEDELLÍN'],
        ], $this->opciones('despachos', ['departamento' => '05', 'municipio' => '001', 'entidad' => '31', 'especialidad' => '03']));
    }

    public function test_despachos_por_texto(): void
    {
        $this->assertSame(['050014003007', '052664003001'],
            array_column($this->opciones('despachos', ['departamento' => '05', 'q' => 'civil municipal']), 'codigo'));
        // Sin tildes ni mayúsculas, en todo el catálogo activo.
        $this->assertSame(['050013103001', '050013103002'], array_column($this->opciones('despachos', ['q' => 'circuito de medellin']), 'codigo'));
        $this->assertSame([], $this->opciones('despachos', ['q' => 'popayan']));
    }

    public function test_cada_nivel_exige_el_anterior_y_codigos_validos(): void
    {
        $this->actingAs($this->admin);
        $this->getJson(route('casos.juzgados.municipios'))->assertStatus(422)->assertJsonValidationErrors('departamento');
        $this->getJson(route('casos.juzgados.municipios', ['departamento' => '5']))->assertStatus(422);
        $this->getJson(route('casos.juzgados.entidades', ['departamento' => '05']))->assertStatus(422)->assertJsonValidationErrors('municipio');
        $this->getJson(route('casos.juzgados.especialidades', ['departamento' => '05', 'municipio' => '001']))->assertStatus(422)->assertJsonValidationErrors('entidad');
        $this->getJson(route('casos.juzgados.despachos', ['departamento' => '05', 'municipio' => '001', 'entidad' => '31']))
            ->assertStatus(422)->assertJsonValidationErrors(['especialidad' => 'Elija la especialidad o escriba al menos 3 letras del nombre del despacho.']);
        $this->getJson(route('casos.juzgados.despachos', ['q' => 'ci']))->assertStatus(422);
    }

    public function test_preseleccion_por_codigo_con_todos_los_niveles(): void
    {
        $this->actingAs($this->admin)->getJson(route('casos.juzgados.codigo', ['codigo' => '052664003001']))
            ->assertOk()
            ->assertExactJson(['despacho' => [
                'codigo' => '052664003001',
                'nombre' => 'JUZGADO 001 CIVIL MUNICIPAL DE ENVIGADO',
                'departamento' => ['codigo' => '05', 'nombre' => 'ANTIOQUIA'],
                'municipio' => ['codigo' => '266', 'nombre' => 'ENVIGADO'],
                'entidad' => ['codigo' => '40', 'nombre' => 'JUZGADO MUNICIPAL'],
                'especialidad' => ['codigo' => '03', 'nombre' => 'CIVIL'],
            ]]);
    }

    public function test_preseleccion_de_codigo_desconocido_o_inactivo_es_404(): void
    {
        $this->actingAs($this->admin);
        $this->getJson(route('casos.juzgados.codigo', ['codigo' => '050013103555']))->assertNotFound()->assertExactJson(['despacho' => null]);
        $this->getJson(route('casos.juzgados.codigo', ['codigo' => '050013103099']))->assertNotFound();
        $this->getJson('/casos/juzgados/codigo/12345')->assertNotFound();
    }

    public function test_requiere_sesion_y_organizacion_que_puede_crear_casos(): void
    {
        $this->getJson(route('casos.juzgados.departamentos'))->assertUnauthorized();

        $asistente = $this->usuarioDe($this->admin->organizacion, Rol::Asistente);
        $this->actingAs($asistente)->getJson(route('casos.juzgados.departamentos'))->assertForbidden();

        $superadmin = User::factory()->create();
        $superadmin->forceFill(['rol' => Rol::Superadmin])->save();
        $this->actingAs($superadmin)->getJson(route('casos.juzgados.departamentos'))->assertForbidden();

        $suspendida = $this->organizacionActiva('Suspendida');
        $suspendida->forceFill(['estado' => EstadoOrganizacion::Suspendida])->save();
        $this->actingAs($this->usuarioDe($suspendida, Rol::AdminOrganizacion))->getJson(route('casos.juzgados.departamentos'))->assertRedirect(route('cuenta.estado'));

        $abogado = $this->usuarioDe($this->admin->organizacion, Rol::Abogado);
        $this->actingAs($abogado)->getJson(route('casos.juzgados.departamentos'))->assertOk();
    }

    public function test_consultas_acotadas_y_en_cache(): void
    {
        $filtros = ['departamento' => '05', 'municipio' => '001', 'entidad' => '31', 'especialidad' => '03'];
        $contar = function (string $nivel, array $f): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->getJson(route('casos.juzgados.'.$nivel, $f))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $this->actingAs($this->admin)->getJson(route('casos.juzgados.departamentos'))->assertOk(); // calienta la sesión
        $base = $contar('departamentos', []); // en caché: solo autenticación y middleware

        foreach (['departamentos' => [], 'municipios' => ['departamento' => '05'], 'despachos' => $filtros] as $nivel => $f) {
            app(OpcionesJuzgados::class)->olvidar();
            $frio = $contar($nivel, $f);
            $this->assertLessThanOrEqual($base + 1, $frio, $nivel); // una sola consulta al catálogo
            $this->assertSame($base, $contar($nivel, $f), $nivel); // segunda vez: desde la caché
        }

        // Preselección en frío: el despacho y las cuatro listas de sus niveles, nada más.
        app(OpcionesJuzgados::class)->olvidar();
        $this->assertLessThanOrEqual($base + 5, $contar('codigo', ['codigo' => '050013103001']));

        // El número de consultas no crece con el catálogo.
        for ($i = 10; $i < 60; $i++) {
            $this->despacho('0500131030'.$i, 'JUZGADO 0'.$i.' CIVIL DEL CIRCUITO DE MEDELLÍN', ['departamento' => 'ANTIOQUIA', 'municipio' => 'MEDELLÍN']);
        }
        app(OpcionesJuzgados::class)->olvidar();
        $this->assertLessThanOrEqual($base + 1, $contar('despachos', $filtros));
        $this->assertCount(52, $this->opciones('despachos', $filtros));
    }

    public function test_la_cache_se_renueva_al_importar_el_catalogo(): void
    {
        $this->assertCount(2, $this->opciones('departamentos'));
        $this->despacho('110013103001', 'JUZGADO 001 CIVIL DEL CIRCUITO DE BOGOTÁ', ['departamento' => 'BOGOTÁ']);
        $this->assertCount(2, $this->opciones('departamentos')); // en caché

        app(OpcionesJuzgados::class)->olvidar(); // lo llaman los importadores del catálogo
        $this->assertCount(3, $this->opciones('departamentos'));

        // Un código nuevo visto en CPNU también renueva las listas.
        (new EnriquecedorCatalogo)->desdeInstancia(new Instancia(['cod_despacho' => '760013110006', 'despacho_nombre' => 'JUZGADO 006 DE FAMILIA DE CALI']));
        $this->assertContains('76', array_column($this->opciones('departamentos'), 'codigo'));
    }

    public function test_limite_de_60_por_minuto_por_usuario(): void
    {
        $this->actingAs($this->admin);
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(route('casos.juzgados.departamentos'))->assertOk();
        }
        $this->getJson(route('casos.juzgados.departamentos'))->assertStatus(429);

        // Otro usuario tiene su propio cupo.
        $this->actingAs($this->usuarioDe($this->admin->organizacion, Rol::Abogado))->getJson(route('casos.juzgados.departamentos'))->assertOk();
    }
}
