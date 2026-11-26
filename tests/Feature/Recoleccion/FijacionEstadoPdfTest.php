<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Actuacion;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** La fijación leída del PDF del estado (origen estado_pdf) prevalece sobre las demás. */
class FijacionEstadoPdfTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    private const RAD = '08001311000920260012300';

    private Instancia $inst;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        $this->prepararEscenarioEstados();
        $this->inst = $this->instanciaSeguida(self::RAD, self::FAM9);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actuacion(int $id, string $nombre, string $fecha, ?string $inicial = null): Actuacion
    {
        return Actuacion::create([
            'instancia_id' => $this->inst->id, 'cpnu_id_reg_actuacion' => $id, 'nombre' => $nombre,
            'fecha_actuacion' => $fecha, 'fecha_registro' => $fecha, 'fecha_inicial' => $inicial,
            'es_fijacion_estado' => $nombre === 'Fijacion Estado',
        ]);
    }

    private function recalcular(): void
    {
        app(ReconciliadorCaso::class)->recolectar($this->inst->caso, new CpnuFalso, new PortalFalso, []);
    }

    public function test_estado_pdf_gana_sobre_la_fijacion_de_cpnu_y_conserva_el_vinculo(): void
    {
        $auto = $this->actuacion(1, 'Auto admite demanda', '2026-11-25');
        // CPNU registra una fijación de otro día con la misma fechaRegistro (paso 1 daría 27-11).
        $this->actuacion(2, 'Fijacion Estado', '2026-11-25', '2026-11-27');
        // El estado principal del PDF es del 27; la fila es de otro estado del mismo PDF, del 26.
        $pub = $this->publicacionEstadoLeida('estado 203 sin fecha en el titulo.pdf', '2026-11-27');
        $this->vincularCaso($pub, $this->inst->caso_id, $this->inst->id, 'automatica');
        $fila = EstadoFila::create([
            'publicacion_id' => $pub->id, 'caso_id' => $this->inst->caso_id, 'instancia_id' => $this->inst->id,
            'radicado' => self::RAD, 'fecha_auto' => '2026-11-25', 'fecha_estado' => '2026-11-26',
            'anotacion' => 'AUTO ADMITE', 'anotacion_hash' => EstadoFila::hash('AUTO ADMITE'),
            'asignacion' => EstadoFila::AUTOMATICA, 'confirmada_cpnu_at' => now(),
        ]);
        DB::table('actuacion_publicacion')->insert([
            'actuacion_id' => $auto->id, 'publicacion_id' => $pub->id, 'confianza' => 'alta',
            'origen' => 'estado_fila', 'estado_fila_id' => $fila->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recalcular();

        $auto->refresh();
        $this->assertSame('2026-11-26', $auto->fecha_fijacion?->toDateString());
        $this->assertSame('estado_pdf', $auto->fecha_fijacion_origen);
        $this->assertSame('203', $auto->numero_estado);
        $this->assertFalse($auto->fecha_fijacion_ambigua);
        $this->assertSame('alta', DB::table('actuacion_publicacion')->where('actuacion_id', $auto->id)->where('publicacion_id', $pub->id)->value('confianza'));
        // La fecha leída del PDF no se pisa con la del título (que no la trae).
        $this->assertSame('2026-11-27', $pub->refresh()->fecha_fijacion?->toDateString());
    }

    public function test_sin_vinculo_alta_al_estado_leido_sigue_la_regla_de_siempre(): void
    {
        $auto = $this->actuacion(1, 'Auto admite demanda', '2026-11-25');
        $this->actuacion(2, 'Fijacion Estado', '2026-11-25', '2026-11-27');
        $pub = $this->publicacionEstadoLeida(self::PREF_FAM9.'_26-11-2026 (1).pdf', '2026-11-26');
        $this->vincularCaso($pub, $this->inst->caso_id, $this->inst->id, 'automatica');
        DB::table('actuacion_publicacion')->insert([
            'actuacion_id' => $auto->id, 'publicacion_id' => $pub->id, 'confianza' => 'por_revisar',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recalcular();

        $auto->refresh();
        $this->assertSame('2026-11-27', $auto->fecha_fijacion?->toDateString());
        $this->assertSame('cpnu_fijacion', $auto->fecha_fijacion_origen);
    }

    public function test_vinculo_alta_al_estado_leido_que_no_viene_de_una_fila_no_da_estado_pdf(): void
    {
        $auto = $this->actuacion(1, 'Auto admite demanda', '2026-11-25');
        $this->actuacion(2, 'Fijacion Estado', '2026-11-25', '2026-11-27');
        $pub = $this->publicacionEstadoLeida(self::PREF_FAM9.'_26-11-2026 (1).pdf', '2026-11-26');
        $this->vincularCaso($pub, $this->inst->caso_id, $this->inst->id, 'automatica');
        DB::table('actuacion_publicacion')->insert([
            'actuacion_id' => $auto->id, 'publicacion_id' => $pub->id, 'confianza' => 'alta',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recalcular();

        $auto->refresh();
        $this->assertSame('cpnu_fijacion', $auto->fecha_fijacion_origen);
        $this->assertSame(0, DB::table('actuacion_publicacion')->count());
    }
}
