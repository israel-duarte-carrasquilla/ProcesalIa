<?php

namespace Tests\Feature\Recoleccion;

use App\Dominio\Estados\LectorEstadoJusticiaXxi;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Portal\TextoPdf;
use App\Jobs\RecolectarLote;
use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\RegistradorEstado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Corrección de la regla del radicado exacto al leer el estado (Plan 2c, Task 10, revisión): el
 * encabezado del PDF dice el juzgado. Si no es el de la instancia asignada por radicado_exacto,
 * se reasigna a la que sí encaja o baja a por_revisar y el caso va a prioritaria. Nunca se tocan
 * las asignaciones por estado_pdf, cpnu ni manual. Datos sintéticos.
 */
class CorreccionRadicadoExactoTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    private const RAD = '08001311000920260044400';

    private const TITULO = 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf';

    private const EJECUCION = 'Juzgado De Ejecucion - Familia 001 Barranquilla';

    private Caso $caso;

    private Instancia $familia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioEstados();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class]);
        Queue::fake([RecolectarLote::class]);
        $this->familia = $this->instanciaSeguida(self::RAD, self::FAM9);
        $this->caso = Caso::findOrFail($this->familia->caso_id);
        // La búsqueda por radicado trae un estado sin juzgado en el título: radicado_exacto.
        $portal = new PortalFalso;
        $portal->resultados[self::RAD] = [PortalFalso::resultado(9201, self::TITULO)];
        app(ReconciliadorCaso::class)->recolectar($this->caso, new CpnuFalso, $portal, ['portal']);
        $this->assertSame([$this->familia->id, 'automatica', 'radicado_exacto'], $this->asignacion());
    }

    private function asignacion(): array
    {
        $cp = DB::table('caso_publicacion')->sole();

        return [$cp->instancia_id === null ? null : (int) $cp->instancia_id, $cp->asignacion, $cp->asignacion_regla];
    }

    /** Lee el PDF del estado (encabezado $juzgado) como lo hace la carga inicial o la corrida. */
    private function leerEstado(string $juzgado, ?DespachoPortal $fila = null, string $radicado = self::RAD): void
    {
        $lineas = self::lineasEstado($juzgado, '168', 'Miércoles, 18 De Noviembre De 2026', [[$radicado, '17/11/2026', 'AUTO X']]);
        $estados = (new LectorEstadoJusticiaXxi)->leer((new TextoPdf)->extraer(self::pdf($lineas)));
        app(RegistradorEstado::class)->registrar(PortalFalso::resultado(9201, self::TITULO), null, $estados, $fila, null);
    }

    public function test_encabezado_de_otro_juzgado_baja_a_por_revisar_y_va_a_prioritaria(): void
    {
        Log::spy();

        $this->leerEstado(self::EJECUCION);

        $this->assertSame([null, 'por_revisar', null], $this->asignacion());
        Queue::assertPushedOn('prioritaria', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [(int) $this->caso->id]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c = []) => str_contains($m, 'radicado exacto') && ($c['caso_id'] ?? null) === (int) $this->caso->id)->once();
    }

    public function test_con_otra_instancia_que_encaja_se_reasigna_a_ella(): void
    {
        $ejecucion = $this->instanciaDe((int) $this->caso->id, self::RAD, 'JUZGADO 001 DE EJECUCION DE FAMILIA DE BARRANQUILLA', sufijo: '1');

        $this->leerEstado(self::EJECUCION);

        $this->assertSame([$ejecucion->id, 'automatica', 'estado_pdf'], $this->asignacion());
        Queue::assertNotPushed(RecolectarLote::class);
    }

    public function test_encabezado_de_su_juzgado_la_confirma(): void
    {
        $fila = $this->despachoPortal(self::FAM9, self::PREF_FAM9);

        $this->leerEstado(self::JUZGADO_FAM9, $fila);

        $this->assertSame([$this->familia->id, 'automatica', 'estado_pdf'], $this->asignacion());
    }

    public function test_estado_sin_fila_del_caso_y_de_otro_juzgado_baja_a_por_revisar(): void
    {
        // El estado leído no lista el radicado del caso (otro radicado, ajeno).
        $this->leerEstado(self::EJECUCION, radicado: '08001311000920260044999');

        $this->assertSame([null, 'por_revisar', null], $this->asignacion());
        Queue::assertPushedOn('prioritaria', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [(int) $this->caso->id]);
    }

    public function test_estado_sin_fila_del_caso_de_su_juzgado_la_confirma(): void
    {
        $fila = $this->despachoPortal(self::FAM9, self::PREF_FAM9);

        $this->leerEstado(self::JUZGADO_FAM9, $fila, '08001311000920260044999');

        $this->assertSame([$this->familia->id, 'automatica', 'estado_pdf'], $this->asignacion());
    }

    public function test_nunca_baja_una_asignacion_por_estado_pdf_cpnu_o_manual(): void
    {
        foreach (['estado_pdf', 'cpnu', 'manual'] as $regla) {
            DB::table('caso_publicacion')->update(['asignacion_regla' => $regla, 'instancia_id' => $this->familia->id, 'asignacion' => 'automatica']);

            $this->leerEstado(self::EJECUCION);

            $this->assertSame([$this->familia->id, 'automatica', $regla], $this->asignacion(), $regla);
        }
    }

    public function test_la_regla_queda_registrada_en_cada_via(): void
    {
        $otra = $this->seguir($this->org, $this->admin, '08001311000920260044500');
        Instancia::create(['caso_id' => $otra->caso_id, 'radicado' => '08001311000920260044500', 'cod_despacho' => '080013110009', 'despacho_nombre' => self::FAM9]);
        $portal = new PortalFalso;
        $portal->resultados['08001311000920260044500'] = [PortalFalso::resultado(9202, 'Auto del proceso 08001311000920260044500 Juzgado 009 de Familia de Barranquilla')];

        app(ReconciliadorCaso::class)->recolectar(Caso::findOrFail($otra->caso_id), new CpnuFalso, $portal, ['portal']);

        $this->assertSame('nombre', DB::table('caso_publicacion')->where('caso_id', $otra->caso_id)->value('asignacion_regla'));
    }
}
