<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\DocumentoCpnu;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
use App\Models\Publicacion;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Tope de consultas secundarias (documentos de CPNU, vistas del portal) por radicado y por
 * corrida: la primera carga de un caso con mucho historial no martilla la fuente. Lo que pasa
 * del tope se guarda sin documentos/PDF y se completa en las corridas siguientes. Datos sintéticos.
 */
class TopeCargaInicialTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class]);
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
    }

    private function caso(): Caso
    {
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), self::R00);

        return Caso::where('radicado_base', substr(self::R00, 0, 21))->firstOrFail();
    }

    private function correr(Caso $caso, array $fuentes): void
    {
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, $fuentes);
    }

    public function test_treinta_actuaciones_con_documentos_traen_20_ahora_y_10_en_la_siguiente_corrida(): void
    {
        $this->assertSame(20, config('fuentes.recoleccion.max_documentos_por_corrida'));
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(1, self::R00);
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
        for ($i = 1; $i <= 30; $i++) {
            $id = 100 + $i;
            $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion($id, "Auto {$i}", '2026-05-14', '2026-05-16', conDocumentos: true);
            $this->cpnu->documentos[$id] = [new DocumentoCpnu(9000 + $i, "Auto{$i}.pdf", null, 'PDF', '2026-05-16')];
        }

        $this->correr($caso, ['cpnu']);

        $this->assertCount(20, $this->cpnu->llamadasDe('documentos'));
        $this->assertSame(30, Actuacion::count());
        $this->assertSame(20, Documento::count());
        $diferidas = Actuacion::whereDoesntHave('documentos')->get();
        $this->assertCount(10, $diferidas);
        foreach ($diferidas as $a) {
            $this->assertTrue($a->con_documentos);
            $this->assertSame(0, (int) $a->documentos_intentos);
            $this->assertNull($a->documentos_revisados_at);
        }
        Event::assertDispatchedTimes(ActuacionNueva::class, 30);

        $this->cpnu->llamadas = [];
        $this->correr($caso, ['cpnu']);

        $this->assertCount(10, $this->cpnu->llamadasDe('documentos'));
        $this->assertSame(30, Documento::count());
        $this->assertSame(30, Actuacion::count());
        Event::assertDispatchedTimes(ActuacionNueva::class, 30);
        Event::assertDispatchedTimes(InstanciaNueva::class, 1);
    }

    public function test_el_tope_de_documentos_se_configura(): void
    {
        config(['fuentes.recoleccion.max_documentos_por_corrida' => 2]);
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(1, self::R00);
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
        for ($i = 1; $i <= 5; $i++) {
            $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(100 + $i, "Auto {$i}", '2026-05-14', '2026-05-16', conDocumentos: true);
        }

        $this->correr($caso, ['cpnu']);
        $this->assertCount(2, $this->cpnu->llamadasDe('documentos'));

        $this->cpnu->llamadas = [];
        $this->correr($caso, ['cpnu']);
        $this->assertCount(2, $this->cpnu->llamadasDe('documentos'), 'los reintentos también respetan el tope');
    }

    public function test_treinta_publicaciones_nuevas_piden_20_vistas_ahora_y_10_en_la_siguiente_corrida(): void
    {
        $this->assertSame(20, config('fuentes.recoleccion.max_vistas_por_corrida'));
        $caso = $this->caso();
        for ($i = 1; $i <= 30; $i++) {
            $this->portal->resultados[self::R00][] = PortalFalso::resultado(5000 + $i, "Providencia {$i} ".self::R00);
        }

        $this->correr($caso, ['portal']);

        $this->assertCount(20, $this->portal->llamadasDe('pdf'));
        $this->assertSame(30, Publicacion::count());
        $sinPdf = Publicacion::whereNull('url_pdf')->get();
        $this->assertCount(10, $sinPdf);
        foreach ($sinPdf as $p) {
            $this->assertSame(0, (int) $p->url_pdf_intentos);
            $this->assertNull($p->url_pdf_intentado_at);
        }
        Event::assertDispatchedTimes(PublicacionNueva::class, 30);

        $this->portal->llamadas = [];
        $this->correr($caso, ['portal']);

        $this->assertCount(10, $this->portal->llamadasDe('pdf'));
        $this->assertSame(0, Publicacion::whereNull('url_pdf')->count());
        $this->assertSame(30, Publicacion::count());
        Event::assertDispatchedTimes(PublicacionNueva::class, 30);
    }
}
