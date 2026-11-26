<?php

namespace Tests\Feature\Catalogo;

use App\Models\CatalogoDespacho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Importación del catálogo desde la portada pública (fixture SINTÉTICO, HTTP simulado). */
class ImportarCatalogoPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 08:00:00');
        config(['fuentes.catalogo.minimo_despachos' => 3, 'fuentes.portal.pausa_ms' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private ?string $html = null;

    private function portada(?string $html = null): void
    {
        $nuevo = $this->html === null;
        $this->html = $html ?? (string) file_get_contents(base_path('tests/Fixtures/portal/inicio_catalogo.html'));
        if ($nuevo) {
            Http::fake(['*/web/publicaciones-procesales/inicio*' => fn () => Http::response($this->html, 200)]);
        }
    }

    public function test_importa_despachos_con_partes_y_nombres_de_los_filtros(): void
    {
        $this->portada();

        $this->artisan('procesalia:importar-catalogo-portal')
            ->expectsOutputToContain('Despachos en la portada: 4; nuevos: 4; actualizados: 0; inactivos: 0.')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/web/publicaciones-procesales/inicio'));
        Http::assertSentCount(1);
        $this->assertSame(4, CatalogoDespacho::count());
        $f = CatalogoDespacho::where('codigo', '080013110009')->sole();
        $this->assertSame('JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA', $f->nombre);
        $this->assertSame(['08', 'ATLÁNTICO', '001', null, '31', 'JUZGADO DE CIRCUITO', '10', 'FAMILIA', '009'], [
            $f->departamento_codigo, $f->departamento, $f->municipio_codigo, $f->municipio,
            $f->entidad_codigo, $f->entidad, $f->especialidad_codigo, $f->especialidad, $f->numero,
        ]);
        $this->assertSame('portal', $f->fuente);
        $this->assertTrue($f->activo);
        $this->assertSame('2026-11-29 08:00:00', $f->visto_at->format('Y-m-d H:i:s'));
        // Valor con espacio inicial (" 110013109032").
        $this->assertTrue(CatalogoDespacho::where('codigo', '110013109032')->exists());
        $this->assertSame(['JUZGADO MUNICIPAL', 'PROMISCUO', 'CESAR'], array_values(CatalogoDespacho::where('codigo', '200134089002')
            ->first(['entidad', 'especialidad', 'departamento'])->toArray()));
    }

    public function test_actualizacion_marca_inactivos_sin_borrar_y_no_pisa_lo_del_archivo(): void
    {
        CatalogoDespacho::create([
            'codigo' => '080013199001', 'nombre' => 'JUZGADO QUE YA NO ESTÁ', 'fuente' => 'portal', 'activo' => true,
            'visto_at' => now()->subWeek(), ...CatalogoDespacho::columnasDeCodigo('080013199001'),
        ]);
        CatalogoDespacho::create([
            'codigo' => '080013110009', 'nombre' => 'NOMBRE VIEJO', 'fuente' => 'archivo', 'activo' => true,
            'municipio' => 'BARRANQUILLA', 'distrito' => 'BARRANQUILLA', 'circuito' => 'BARRANQUILLA',
            ...CatalogoDespacho::columnasDeCodigo('080013110009'),
        ]);
        CatalogoDespacho::create([
            'codigo' => '470013103001', 'nombre' => 'SOLO DEL ARCHIVO', 'fuente' => 'archivo', 'activo' => true,
            ...CatalogoDespacho::columnasDeCodigo('470013103001'),
        ]);
        $this->portada();

        $this->artisan('procesalia:importar-catalogo-portal')
            ->expectsOutputToContain('nuevos: 3; actualizados: 1; inactivos: 1.')
            ->assertSuccessful();

        $this->assertSame(6, CatalogoDespacho::count());
        $this->assertFalse(CatalogoDespacho::where('codigo', '080013199001')->value('activo'));
        $this->assertTrue((bool) CatalogoDespacho::where('codigo', '470013103001')->value('activo'));
        $f = CatalogoDespacho::where('codigo', '080013110009')->sole();
        $this->assertSame(['JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA', 'portal', 'BARRANQUILLA', 'BARRANQUILLA', 'BARRANQUILLA'],
            [$f->nombre, $f->fuente, $f->municipio, $f->distrito, $f->circuito]);

        // Vuelve a aparecer: activo otra vez. Repetir sin cambios no cuenta actualizados.
        $html = str_replace('</select>
</form>', '<option value="080013199001">080013199001 - JUZGADO QUE VOLVIÓ</option></select>
</form>', (string) file_get_contents(base_path('tests/Fixtures/portal/inicio_catalogo.html')));
        $this->portada($html);
        Carbon::setTestNow('2026-12-06 08:00:00');
        $this->artisan('procesalia:importar-catalogo-portal')
            ->expectsOutputToContain('Despachos en la portada: 5; nuevos: 0; actualizados: 1; inactivos: 0.')
            ->assertSuccessful();
        $this->assertTrue(CatalogoDespacho::where('codigo', '080013199001')->value('activo'));
    }

    public function test_portada_con_muy_pocos_despachos_no_cambia_nada(): void
    {
        config(['fuentes.catalogo.minimo_despachos' => 1000]);
        CatalogoDespacho::create([
            'codigo' => '080013199001', 'nombre' => 'X', 'fuente' => 'portal', 'activo' => true,
            ...CatalogoDespacho::columnasDeCodigo('080013199001'),
        ]);
        $this->portada();

        $this->artisan('procesalia:importar-catalogo-portal')->assertFailed();

        $this->assertSame(1, CatalogoDespacho::count());
        $this->assertTrue(CatalogoDespacho::sole()->activo);
    }

    public function test_falla_del_portal_no_cambia_nada(): void
    {
        config(['fuentes.portal.reintentos' => 0]);
        Http::fake(['*' => Http::response('error', 503)]);

        $this->artisan('procesalia:importar-catalogo-portal')->assertFailed();
        $this->assertSame(0, CatalogoDespacho::count());
    }

    public function test_portada_con_menos_del_80_por_ciento_de_los_activos_no_inactiva_nada(): void
    {
        Log::spy();
        // 6 activos del portal; la portada trae 4 (67 %): se aborta sin tocar nada.
        foreach (['080013199001', '080013199002', '080013110009', '110013109032', '200134089002', '080013103002'] as $c) {
            CatalogoDespacho::create(['codigo' => $c, 'nombre' => 'X', 'fuente' => 'portal', 'activo' => true,
                'visto_at' => now()->subWeek(), ...CatalogoDespacho::columnasDeCodigo($c)]);
        }
        $this->portada();

        $this->artisan('procesalia:importar-catalogo-portal')->assertFailed();

        $this->assertSame(6, CatalogoDespacho::where('activo', true)->count());
        $this->assertSame(6, CatalogoDespacho::where('nombre', 'X')->count());
        Log::shouldHaveReceived('warning')->once();
    }
}
