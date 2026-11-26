<?php

namespace Tests\Feature\Recoleccion;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Enums\Rol;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\Seguimiento;
use App\Models\User;
use App\Recoleccion\CoincidenciaEstado;
use App\Recoleccion\DirectorioDespachos;
use App\Recoleccion\ReconciliadorPortal;
use App\Recoleccion\ResultadoRecoleccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * El juzgado actual confirmado al registrar el caso (Plan 2c, Task 9) en el recolector: vincula
 * el caso al directorio antes de CPNU y desempata la asignación. Datos sintéticos.
 */
class JuzgadoConfirmadoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const COD = '080013110009';

    private const FAM9 = 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA';

    private const PREF = 'juzgado de circuito - familia 009 barranquilla';

    /** Radicado en un juzgado de radicación distinto del actual (el proceso pasó al 009 de familia). */
    private const RAD = '08001311000420250033100';

    private Organizacion $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seguirConfirmado(string $radicado, ?string $cod, ?Organizacion $org = null): Seguimiento
    {
        $org ??= $this->org;
        $por = $org->is($this->org) ? $this->admin : $this->usuarioDe($org, Rol::AdminOrganizacion);

        return app(SeguirCaso::class)->ejecutar($org, $por, Radicado::desdeTexto($radicado), [], null, $cod);
    }

    private function juzgado(?string $codigo = self::COD): DespachoPortal
    {
        return DespachoPortal::create(['despacho_nombre' => self::FAM9, 'codigo' => $codigo, 'prefijo_portal' => self::PREF, 'origen' => 'generado']);
    }

    private function directorio(): DirectorioDespachos
    {
        return app(DirectorioDespachos::class);
    }

    // ------------------------------------------------------------------ directorio

    public function test_caso_sin_instancia_cae_en_el_juzgado_confirmado_por_codigo(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        $this->juzgado();

        $p = $this->directorio()->pendientes();
        $this->assertSame([self::FAM9], $p->pluck('despacho_nombre')->all());
        $this->assertSame(self::COD, $p[0]->codigo);
        $this->assertSame([$seg->caso_id], $this->directorio()->casosDeDespacho(self::FAM9));
        // Sigue también por radicado hasta que CPNU traiga la instancia.
        $this->assertSame([self::RAD], $this->directorio()->radicadosSinDespacho()->all());
    }

    public function test_caso_con_instancias_privadas_sin_nombre_cae_en_el_juzgado_confirmado(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        $this->juzgado();
        $this->dosPrivadas($seg->caso_id);

        $this->assertSame([$seg->caso_id], $this->directorio()->casosDeDespacho(self::FAM9));
        $this->assertSame([self::RAD], $this->directorio()->radicadosSinDespacho()->all());
    }

    public function test_dos_organizaciones_con_juzgados_distintos_no_vinculan_ninguno(): void
    {
        $this->seguirConfirmado(self::RAD, self::COD);
        $this->seguirConfirmado(self::RAD, '080013110004', $this->organizacionActiva('Otra'));
        $this->juzgado();

        $this->assertCount(0, $this->directorio()->pendientes());
    }

    public function test_sin_confirmacion_o_sin_fila_del_codigo_no_cae_en_ningun_juzgado(): void
    {
        $this->seguirConfirmado(self::RAD, null);
        $this->juzgado();
        $this->assertCount(0, $this->directorio()->pendientes());

        $this->seguirConfirmado('08001311000420250044400', '080013110001'); // código sin fila en el directorio
        $this->assertCount(0, $this->directorio()->pendientes());
        $this->assertCount(2, $this->directorio()->radicadosSinDespacho());
    }

    public function test_con_instancia_manda_la_instancia_y_no_el_confirmado(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        $this->juzgado();
        Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => '080013110004', 'despacho_nombre' => 'JUZGADO 004 DE FAMILIA DE BARRANQUILLA']);

        $this->assertSame(['JUZGADO 004 DE FAMILIA DE BARRANQUILLA'], $this->directorio()->pendientes()->pluck('despacho_nombre')->all());
        $this->assertSame([], $this->directorio()->casosDeDespacho(self::FAM9));
    }

    public function test_seguimiento_terminado_no_cuenta(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        $seg->forceFill(['activo_hasta' => '2026-11-01'])->save();
        $this->juzgado();

        $this->assertCount(0, $this->directorio()->pendientes());
    }

    // ------------------------------------------------------------------ códigos por caso

    public function test_codigo_confirmado_por_caso_y_contradiccion_entre_organizaciones(): void
    {
        $a = $this->seguirConfirmado(self::RAD, self::COD);
        $b = $this->seguirConfirmado('08001311000420250044400', self::COD);
        $this->seguirConfirmado('08001311000420250044400', self::COD, $this->organizacionActiva('Otra')); // la misma
        $c = $this->seguirConfirmado('08001311000420250055500', self::COD);
        $this->seguirConfirmado('08001311000420250055500', '080013110001', $this->organizacionActiva('Tercera')); // otra
        $d = $this->seguirConfirmado('08001311000420250066600', null);

        $this->assertSame([$a->caso_id => self::COD, $b->caso_id => self::COD],
            Seguimiento::codigosConfirmados([$a->caso_id, $b->caso_id, $c->caso_id, $d->caso_id]));
        $this->assertSame([], Seguimiento::codigosConfirmados([]));
    }

    // ------------------------------------------------------------------ desempate

    /** @return array{0: Instancia, 1: Instancia} dos instancias del mismo radicado sin juzgado comprobado */
    private function dosPrivadas(int $casoId): array
    {
        return [
            Instancia::create(['caso_id' => $casoId, 'radicado' => self::RAD, 'cod_despacho' => self::COD, 'cod_despacho_provisional' => true, 'es_privado' => true]),
            Instancia::create(['caso_id' => $casoId, 'radicado' => self::RAD, 'cod_despacho' => 'P4455', 'cod_despacho_provisional' => true, 'es_privado' => true]),
        ];
    }

    public function test_estado_del_juzgado_confirmado_desempata_entre_instancias_sin_juzgado(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        [$buena, $otra] = $this->dosPrivadas($seg->caso_id);
        $c = new CoincidenciaEstado;

        $this->assertNull($c->elegir(collect([$buena, $otra]), $this->juzgado(), 'Juzgado De Circuito - Familia 009 Barranquilla'));
        $this->assertSame($buena->id, $c->elegir(collect([$buena, $otra]), DespachoPortal::sole(), 'Juzgado De Circuito - Familia 009 Barranquilla', self::COD)?->id);
    }

    public function test_estado_de_otro_juzgado_nunca_se_desempata_con_el_confirmado(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        [$buena, $otra] = $this->dosPrivadas($seg->caso_id);
        $otroJuzgado = DespachoPortal::create(['despacho_nombre' => 'JUZGADO 004 DE FAMILIA DE BARRANQUILLA', 'codigo' => '080013110004', 'prefijo_portal' => 'x', 'origen' => 'generado']);

        $this->assertNull((new CoincidenciaEstado)->elegir(collect([$buena, $otra]), $otroJuzgado, 'Juzgado De Circuito - Familia 004 Barranquilla', self::COD));
    }

    public function test_juzgado_sin_codigo_desempata_solo_entre_las_que_lo_aceptan(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        // CPNU nombra igual a dos despachos (p. ej. uno de descongestión): el comparador acepta ambos.
        $buena = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => self::COD, 'despacho_nombre' => self::FAM9]);
        $gemela = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => '080013110109', 'despacho_nombre' => self::FAM9]);
        $ajena = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => '080013103001', 'despacho_nombre' => 'JUZGADO 001 CIVIL DEL CIRCUITO DE BARRANQUILLA']);
        $sinCodigo = $this->juzgado(null);
        $c = new CoincidenciaEstado;

        $this->assertNull($c->elegir(collect([$buena, $gemela, $ajena]), $sinCodigo, 'Juzgado De Circuito - Familia 009 Barranquilla'));
        $this->assertSame($buena->id, $c->elegir(collect([$buena, $gemela, $ajena]), $sinCodigo, 'Juzgado De Circuito - Familia 009 Barranquilla', self::COD)?->id);
        // El confirmado es la ajena, que no acepta este juzgado: no se adivina.
        $this->assertNull($c->elegir(collect([$buena, $gemela, $ajena]), $sinCodigo, 'Juzgado De Circuito - Familia 009 Barranquilla', '080013103001'));
    }

    public function test_publicacion_por_radicado_desempata_con_el_confirmado(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        $a = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => self::COD]);
        $b = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => '080013110004']);
        $portal = app(ReconciliadorPortal::class);
        $texto = 'Auto del proceso '.self::RAD;

        $this->assertNull($portal->asignarInstancia($texto, collect([$a, $b])));
        $this->assertSame($a->id, $portal->asignarInstancia($texto, collect([$a, $b]), self::COD)?->id);
        // Una sola candidata: el confirmado no cambia nada (ni la descarta).
        $this->assertSame($b->id, $portal->asignarInstancia($texto, collect([$b]), self::COD)?->id);
        // Sin ninguna candidata con ese código, sigue sin asignar.
        $this->assertNull($portal->asignarInstancia($texto, collect([$a, $b]), '080013110001'));
    }

    // ------------------------------------------------------------------ publicaciones por radicado (portal)

    /** Caso confirmado en el 009 con dos instancias sin nombre del mismo radicado (009 y 004). */
    private function casoConDosInstancias(): array
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        $nueve = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => self::COD]);
        $cuatro = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RAD, 'cod_despacho' => '080013110004']);
        $this->juzgado();
        DespachoPortal::create(['despacho_nombre' => 'JUZGADO 004 DE FAMILIA DE BARRANQUILLA', 'codigo' => '080013110004',
            'prefijo_portal' => 'juzgado de circuito - familia 004 barranquilla', 'origen' => 'generado']);

        return [$seg, $nueve, $cuatro];
    }

    private function publicarPorRadicado(Seguimiento $seg, string $titulo): object
    {
        $portal = new PortalFalso;
        $portal->resultados[self::RAD] = [PortalFalso::resultado(9301, $titulo, extracto: 'Proceso '.self::RAD)];
        app(ReconciliadorPortal::class)->radicado($seg->caso()->firstOrFail(), self::RAD, $portal, new ResultadoRecoleccion);

        return DB::table('caso_publicacion')->sole();
    }

    public function test_publicacion_del_juzgado_confirmado_desempata(): void
    {
        [$seg, $nueve] = $this->casoConDosInstancias();

        $cp = $this->publicarPorRadicado($seg, self::PREF.'_25-11-2026 (1).pdf');

        $this->assertSame([$nueve->id, 'automatica'], [(int) $cp->instancia_id, $cp->asignacion]);
    }

    public function test_publicacion_de_otro_juzgado_no_va_a_la_instancia_confirmada(): void
    {
        [$seg] = $this->casoConDosInstancias();

        $cp = $this->publicarPorRadicado($seg, 'juzgado de circuito - familia 004 barranquilla_25-11-2026 (1).pdf');

        $this->assertSame([null, 'por_revisar'], [$cp->instancia_id, $cp->asignacion]);
    }

    public function test_publicacion_sin_juzgado_en_el_titulo_no_desempata(): void
    {
        [$seg] = $this->casoConDosInstancias();

        $cp = $this->publicarPorRadicado($seg, 'Auto que admite la demanda');

        $this->assertSame([null, 'por_revisar'], [$cp->instancia_id, $cp->asignacion]);
    }

    // ------------------------------------------------------------------ vigencia de la confirmación

    public function test_instancia_nueva_despues_de_la_confirmacion_la_vence(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        [$buena, $otra] = $this->dosPrivadas($seg->caso_id); // carga inicial de CPNU, a la misma hora
        $juzgado = $this->juzgado();
        $this->assertSame([$seg->caso_id => self::COD], Seguimiento::codigosConfirmados([$seg->caso_id]));

        // Días después CPNU muestra otra instancia (traslado): la confirmación ya no vale.
        Carbon::setTestNow(now()->addDays(3));
        Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => substr(self::RAD, 0, 21).'01', 'cod_despacho' => '080013110004', 'despacho_nombre' => 'JUZGADO 004 DE FAMILIA DE BARRANQUILLA']);

        $this->assertSame([], Seguimiento::codigosConfirmados([$seg->caso_id]));
        $this->assertNull((new CoincidenciaEstado)->elegir(collect([$buena, $otra]), $juzgado, 'Juzgado De Circuito - Familia 009 Barranquilla', null));
        $this->assertSame([], $this->directorio()->casosDeDespacho(self::FAM9));

        // Una confirmación nueva vuelve a valer.
        $this->seguirConfirmado(self::RAD, '080013110004');
        $this->assertSame([$seg->caso_id => '080013110004'], Seguimiento::codigosConfirmados([$seg->caso_id]));
    }

    public function test_la_primera_carga_de_cpnu_tras_confirmar_no_la_vence(): void
    {
        $seg = $this->seguirConfirmado(self::RAD, self::COD);
        Carbon::setTestNow(now()->addHours(5)); // CPNU responde horas después
        $this->dosPrivadas($seg->caso_id);
        Carbon::setTestNow(now()->addMinutes(20)); // la misma carga sigue
        Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => substr(self::RAD, 0, 21).'01', 'cod_despacho' => self::COD]);

        $this->assertSame([$seg->caso_id => self::COD], Seguimiento::codigosConfirmados([$seg->caso_id]));
        Carbon::setTestNow(now()->addDay());
        Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => substr(self::RAD, 0, 21).'02', 'cod_despacho' => self::COD]);
        $this->assertSame([], Seguimiento::codigosConfirmados([$seg->caso_id]));
    }
}
