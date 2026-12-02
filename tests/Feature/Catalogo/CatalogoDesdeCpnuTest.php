<?php

namespace Tests\Feature\Catalogo;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Models\Caso;
use App\Models\CatalogoDespacho;
use App\Models\Instancia;
use App\Recoleccion\EnriquecedorCatalogo;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\Feature\Recoleccion\CpnuFalso;
use Tests\Feature\Recoleccion\PortalFalso;
use Tests\TestCase;

/** CPNU agrega al catálogo cada código real que no tiene. Radicados y nombres sintéticos. */
class CatalogoDesdeCpnuTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private CpnuFalso $cpnu;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        $this->cpnu = new CpnuFalso;
    }

    private function caso(string $radicado = self::R00): Caso
    {
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), $radicado);

        return Caso::where('radicado_base', substr($radicado, 0, 21))->firstOrFail();
    }

    private function correr(Caso $caso): void
    {
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, new PortalFalso, ['cpnu']);
    }

    public function test_instancia_con_codigo_real_agrega_el_despacho_que_falta(): void
    {
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(1, self::R00);
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00, '050013103001', 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN');

        $this->correr($caso);

        $f = CatalogoDespacho::sole();
        $this->assertSame(['050013103001', 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'cpnu', '05', '001', '31', '03', '001', true],
            [$f->codigo, $f->nombre, $f->fuente, $f->departamento_codigo, $f->municipio_codigo, $f->entidad_codigo, $f->especialidad_codigo, $f->numero, $f->activo]);
    }

    public function test_no_pisa_un_codigo_que_ya_esta(): void
    {
        CatalogoDespacho::create(['codigo' => '050013103001', 'nombre' => 'NOMBRE DEL PORTAL', 'fuente' => 'portal', 'activo' => true,
            ...CatalogoDespacho::columnasDeCodigo('050013103001')]);
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(1, self::R00);
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00, '050013103001', 'OTRO NOMBRE DE CPNU');

        $this->correr($caso);

        $this->assertSame(['NOMBRE DEL PORTAL', 'portal'], array_values(CatalogoDespacho::sole()->only(['nombre', 'fuente'])));
    }

    public function test_codigo_provisional_o_sin_nombre_no_entra(): void
    {
        $caso = $this->caso();
        $e = new EnriquecedorCatalogo;
        $base = ['caso_id' => $caso->id, 'radicado' => self::R00];
        $e->desdeInstancia(new Instancia([...$base, 'cod_despacho' => '050013103001', 'cod_despacho_provisional' => true, 'despacho_nombre' => 'X']));
        $e->desdeInstancia(new Instancia([...$base, 'cod_despacho' => 'P900101', 'despacho_nombre' => 'X']));
        $e->desdeInstancia(new Instancia([...$base, 'cod_despacho' => '050013103002', 'despacho_nombre' => '  ']));
        $e->desdeInstancia(new Instancia([...$base, 'cod_despacho' => null, 'despacho_nombre' => 'X']));

        $this->assertSame(0, CatalogoDespacho::count());
    }

    public function test_un_mismo_codigo_se_consulta_una_sola_vez_por_corrida(): void
    {
        $e = new EnriquecedorCatalogo;
        $i = new Instancia(['radicado' => self::R00, 'cod_despacho' => '050013103001', 'despacho_nombre' => 'JUZGADO X']);
        DB::enableQueryLog();
        $e->desdeInstancia($i);
        $e->desdeInstancia($i);
        $e->desdeInstancia($i);

        $this->assertCount(2, DB::getQueryLog()); // un exists + un insert
        $this->assertSame(1, CatalogoDespacho::count());
    }
}
