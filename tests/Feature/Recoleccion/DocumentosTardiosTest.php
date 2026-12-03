<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\DocumentoCpnu;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
use App\Recoleccion\ConsultaCpnu;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\ResultadoRecoleccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * CPNU publica a veces la actuación antes que su documento. Una actuación reciente guardada sin
 * documento se vuelve a ver en las revisiones siguientes y, si CPNU ya lo adjunta, se descarga.
 * Datos sintéticos.
 */
class DocumentosTardiosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00', 'America/Bogota')->utc());
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(1, self::R00, '2026-11-27');
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function caso(): Caso
    {
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), self::R00);

        return Caso::where('radicado_base', substr(self::R00, 0, 21))->firstOrFail();
    }

    private function correr(Caso $caso): ResultadoRecoleccion
    {
        // Fuera del refresco semanal (id módulo 7 = día): con MySQL los ids dependen de las pruebas previas.
        \App\Models\Instancia::query()->update(['refresco_completo_at' => now()]);
        return app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, ['cpnu'], ligera: true);
    }

    /** Una vieja con documento, y la del 27-11 registrada hoy (02-12) sin documento aún. */
    private function actuaciones(bool $memorialConDocumento): void
    {
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(10, 'Memorial Al Despacho', '2026-10-21', '2026-10-21', conDocumentos: true),
            CpnuFalso::nuevaActuacion(11, 'Memorial Al Despacho', '2026-11-27', '2026-12-02', conDocumentos: $memorialConDocumento),
        ];
        $this->cpnu->documentos[10] = [new DocumentoCpnu(9010, 'Memorial.pdf', null, 'PDF', null)];
        $this->cpnu->documentos[11] = [new DocumentoCpnu(9011, 'MemorialAlDespacho.pdf', null, 'PDF', null)];
    }

    public function test_el_documento_que_cpnu_adjunta_despues_se_descarga_en_la_siguiente_revision(): void
    {
        $caso = $this->caso();
        $this->actuaciones(memorialConDocumento: false);
        $this->correr($caso);
        $this->assertSame([9010], Documento::pluck('cpnu_id_reg_documento')->map(fn ($i) => (int) $i)->all());
        $this->assertFalse(Actuacion::where('cpnu_id_reg_actuacion', 11)->value('con_documentos'));

        // Al día siguiente CPNU ya adjunta el documento (la fecha de la última actuación no cambia).
        Carbon::setTestNow(now()->addDay());
        $this->actuaciones(memorialConDocumento: true);
        $r = $this->correr($caso);

        $this->assertSame(1, $r->nuevosDocumentos);
        $memorial = Actuacion::where('cpnu_id_reg_actuacion', 11)->firstOrFail();
        $this->assertTrue($memorial->con_documentos);
        $this->assertSame($memorial->id, Documento::where('cpnu_id_reg_documento', 9011)->value('actuacion_id'));
        $this->assertSame([1, 10], end($this->cpnu->actuacionesDesde)); // vuelve hasta la anterior a la pendiente
        $this->assertSame(2, Actuacion::count());
    }

    public function test_pasados_los_dias_de_espera_ya_no_se_vuelve_a_buscar(): void
    {
        $caso = $this->caso();
        $this->actuaciones(memorialConDocumento: false);
        $this->correr($caso);

        Carbon::setTestNow(now()->addDays(ConsultaCpnu::DIAS_DOCUMENTO_TARDIO + 1));
        $this->correr($caso);

        $this->assertNotContains([1, 10], $this->cpnu->actuacionesDesde); // ya no vuelve atrás por la pendiente
        $this->assertCount(1, $this->cpnu->llamadasDe('documentos'));
    }

    public function test_sin_pendientes_de_documento_la_revision_ligera_sigue_siendo_una_consulta(): void
    {
        $caso = $this->caso();
        $this->actuaciones(memorialConDocumento: true);
        $this->correr($caso);
        Carbon::setTestNow(now()->addDay());

        $this->correr($caso);

        $this->assertCount(1, $this->cpnu->llamadasDe('actuaciones')); // una sola consulta: la búsqueda
        $this->assertCount(2, $this->cpnu->llamadasDe('documentos')); // solo las de la primera revisión
    }
}
