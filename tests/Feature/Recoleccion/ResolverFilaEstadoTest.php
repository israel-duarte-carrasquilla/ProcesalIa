<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Actuacion;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use App\Recoleccion\ResolverFilaEstado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reglas para resolver una fila de estado (ruling del dueño: que nada quede por revisar). */
class ResolverFilaEstadoTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    private const RAD = '08001311000920260012300';

    private Instancia $inst;

    private Publicacion $pub;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        $this->prepararEscenarioEstados();
        $this->inst = $this->instanciaSeguida(self::RAD, self::FAM9);
        $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $this->pub = $this->publicacionEstadoLeida(self::PREF_FAM9.'_26-11-2026 (1).pdf', incompleto: true);
        $this->vincularCaso($this->pub, $this->inst->caso_id, null, 'por_revisar');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fila(?int $instanciaId, string $asignacion = EstadoFila::POR_REVISAR): EstadoFila
    {
        return EstadoFila::create([
            'publicacion_id' => $this->pub->id, 'caso_id' => $this->inst->caso_id, 'instancia_id' => $instanciaId,
            'radicado' => self::RAD, 'fecha_auto' => '2026-11-25', 'anotacion' => 'AUTO ADMITE DEMANDA',
            'anotacion_hash' => EstadoFila::hash('AUTO ADMITE DEMANDA'), 'asignacion' => $asignacion,
            'fecha_estado' => '2026-11-26',
        ]);
    }

    private function actuacion(int $id, string $fecha, string $nombre = 'Auto admite demanda', ?Instancia $i = null): Actuacion
    {
        return Actuacion::create([
            'instancia_id' => ($i ?? $this->inst)->id, 'cpnu_id_reg_actuacion' => $id,
            'fecha_actuacion' => $fecha, 'nombre' => $nombre, 'fecha_registro' => $fecha,
        ]);
    }

    private function casoPublicacion(): object
    {
        return DB::table('caso_publicacion')->where('publicacion_id', $this->pub->id)->sole();
    }

    private function resolver(EstadoFila $f): EstadoFila
    {
        app(ResolverFilaEstado::class)->resolver($f);

        return $f->refresh();
    }

    public function test_regla_1_cpnu_con_actuacion_del_mismo_dia_confirma_y_vincula_alta(): void
    {
        $this->actuacion(1, '2026-11-24', 'Auto fija fecha');
        $act = $this->actuacion(2, '2026-11-25');

        $f = $this->resolver($this->fila($this->inst->id));

        $this->assertSame(EstadoFila::AUTOMATICA, $f->asignacion);
        $this->assertNotNull($f->confirmada_cpnu_at);
        $this->assertSame([[$act->id, 'alta', 'estado_fila', $f->id]], DB::table('actuacion_publicacion')->where('publicacion_id', $this->pub->id)
            ->get()->map(fn ($v) => [(int) $v->actuacion_id, $v->confianza, $v->origen, (int) $v->estado_fila_id])->all());
        $cp = $this->casoPublicacion();
        $this->assertSame('automatica', $cp->asignacion);
        $this->assertSame($this->inst->id, (int) $cp->instancia_id);
        // El caso recalcula su fijación en la próxima recolección.
        $this->assertNull($this->inst->caso->refresh()->fijacion_recalculada_at);
    }

    public function test_regla_1_con_varias_actuaciones_del_dia_elige_la_que_encaja_con_la_anotacion(): void
    {
        $this->actuacion(1, '2026-11-25', 'Auto requiere');
        $admite = $this->actuacion(2, '2026-11-25', 'Auto admite demanda');

        $this->resolver($this->fila($this->inst->id));

        $this->assertSame([[$admite->id, 'alta']], DB::table('actuacion_publicacion')->get()
            ->map(fn ($v) => [(int) $v->actuacion_id, $v->confianza])->all());
    }

    public function test_regla_2_privado_radicado_unico_y_juzgado_coincide_da_automatica_media(): void
    {
        $this->inst->forceFill(['es_privado' => true])->save();

        $f = $this->resolver($this->fila($this->inst->id));

        $this->assertSame(EstadoFila::AUTOMATICA_MEDIA, $f->asignacion);
        $this->assertNull($f->confirmada_cpnu_at);
        $this->assertSame(0, DB::table('actuacion_publicacion')->count());
        $cp = $this->casoPublicacion();
        $this->assertSame('automatica', $cp->asignacion);
        $this->assertSame($this->inst->id, (int) $cp->instancia_id);
    }

    public function test_regla_2_sin_actuaciones_en_cpnu_y_fila_sin_instancia_la_encuentra(): void
    {
        $f = $this->resolver($this->fila(null));

        $this->assertSame(EstadoFila::AUTOMATICA_MEDIA, $f->asignacion);
        $this->assertSame($this->inst->id, (int) $f->instancia_id);
    }

    public function test_regla_2_no_aplica_si_el_juzgado_no_coincide(): void
    {
        $this->inst->forceFill(['es_privado' => true, 'despacho_nombre' => self::CIV4])->save();

        $f = $this->resolver($this->fila($this->inst->id));

        $this->assertSame(EstadoFila::POR_REVISAR, $f->asignacion);
    }

    public function test_regla_3_cpnu_con_actuaciones_de_otros_dias_queda_por_revisar(): void
    {
        $this->actuacion(1, '2026-11-20');

        $f = $this->resolver($this->fila($this->inst->id));

        $this->assertSame(EstadoFila::POR_REVISAR, $f->asignacion);
        $this->assertNull($f->confirmada_cpnu_at);
        $this->assertSame('por_revisar', $this->casoPublicacion()->asignacion);
    }

    public function test_regla_3_varias_instancias_con_el_radicado_queda_por_revisar(): void
    {
        $this->instanciaDe($this->inst->caso_id, self::RAD, 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA', [], 'X');
        $this->inst->forceFill(['es_privado' => true])->save();

        $f = $this->resolver($this->fila(null));

        $this->assertSame(EstadoFila::POR_REVISAR, $f->asignacion);
    }

    public function test_varias_instancias_del_juzgado_desempata_el_juzgado_confirmado(): void
    {
        // CPNU nombra igual a dos despachos: las dos aceptan el juzgado del estado.
        $this->instanciaDe($this->inst->caso_id, self::RAD, self::FAM9, [], 'Y');
        $this->actuacion(1, '2026-11-25');
        $sinConfirmar = $this->resolver($this->fila(null));
        $this->assertSame(EstadoFila::POR_REVISAR, $sinConfirmar->asignacion);
        $sinConfirmar->delete();

        Seguimiento::sinAislamiento()->where('caso_id', $this->inst->caso_id)->update(['cod_despacho_confirmado' => $this->inst->cod_despacho, 'despacho_confirmado_at' => now()]);
        $f = $this->resolver($this->fila(null));

        $this->assertSame([EstadoFila::AUTOMATICA, $this->inst->id], [$f->asignacion, (int) $f->instancia_id]);
        $this->assertSame($this->inst->id, (int) $this->casoPublicacion()->instancia_id);
    }

    public function test_una_fila_automatica_no_baja_de_nivel(): void
    {
        $this->inst->forceFill(['es_privado' => true])->save();

        $f = $this->resolver($this->fila($this->inst->id, EstadoFila::AUTOMATICA));

        $this->assertSame(EstadoFila::AUTOMATICA, $f->asignacion);
    }

    public function test_fila_sin_instancia_con_un_solo_candidato_de_otro_juzgado_no_se_confirma(): void
    {
        $this->inst->forceFill(['despacho_nombre' => 'JUZGADO 002 CIVIL MUNICIPAL DE BARRANQUILLA'])->save();
        $this->actuacion(1, '2026-11-25');

        $f = $this->resolver($this->fila(null));

        $this->assertSame(EstadoFila::POR_REVISAR, $f->asignacion);
        $this->assertNull($f->instancia_id);
        $this->assertNull($f->confirmada_cpnu_at);
        $this->assertSame(0, DB::table('actuacion_publicacion')->count());
    }
}
