<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use App\Models\User;
use App\Recoleccion\DirectorioDespachos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Directorio de juzgados en el portal. Nombres, títulos y radicados sintéticos. */
class DirectorioDespachosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const FAM9 = 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA';

    private const FAM1 = 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA';

    private const CIV4 = 'JUZGADO 004 CIVIL MUNICIPAL DE SOLEDAD';

    private const PREF_FAM9 = 'juzgado de circuito - familia 009 barranquilla';

    private Organizacion $org;

    private User $admin;

    private int $entrada = 9000;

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

    private function directorio(): DirectorioDespachos
    {
        return app(DirectorioDespachos::class);
    }

    /** Sigue el radicado y crea su instancia con el nombre de despacho de CPNU. */
    private function instanciaSeguida(string $radicado, ?string $despacho): Instancia
    {
        $seg = $this->seguir($this->org, $this->admin, $radicado);

        return $this->instancia($seg->caso_id, $radicado, $despacho);
    }

    private function instancia(int $casoId, string $radicado, ?string $despacho): Instancia
    {
        return Instancia::create([
            'caso_id' => $casoId, 'radicado' => $radicado,
            'cod_despacho' => substr($radicado, 0, 12), 'despacho_nombre' => $despacho,
        ]);
    }

    /** Publicación guardada; si se da la instancia, queda asignada a ella en caso_publicacion. */
    private function publicacion(string $titulo, ?Instancia $asignada = null): Publicacion
    {
        $pub = Publicacion::create([
            'portal_file_entry_id' => ++$this->entrada,
            'titulo' => $titulo,
            'tipo' => 'estado',
        ]);
        if ($asignada !== null) {
            DB::table('caso_publicacion')->insert([
                'publicacion_id' => $pub->id, 'caso_id' => $asignada->caso_id, 'instancia_id' => $asignada->id,
                'asignacion' => 'automatica', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $pub;
    }

    /** @return array<string, string|null> despacho_nombre => prefijo_portal */
    private function prefijos(): array
    {
        return DespachoPortal::orderBy('despacho_nombre')->pluck('prefijo_portal', 'despacho_nombre')->all();
    }

    public function test_aprende_por_la_asignacion_existente_y_se_queda_con_la_mas_frecuente(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $otra = $this->instanciaSeguida('08758408900420240000200', 'JUZGADO 001 PROMISCUO DE FAMILIA DE MALAMBO');

        $this->publicacion(self::PREF_FAM9.'_24-11-2026 (1).pdf', $fam9);
        $this->publicacion('estado 120 '.self::PREF_FAM9.'_25-11-2026 (1).pdf', $fam9);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (2).pdf', $otra); // asignación minoritaria

        $this->assertSame(1, $this->directorio()->aprender());

        $fila = DespachoPortal::sole();
        $this->assertSame(self::FAM9, $fila->despacho_nombre);
        $this->assertSame(self::PREF_FAM9, $fila->prefijo_portal);
        $this->assertSame('aprendido', $fila->origen);
    }

    public function test_la_asignacion_existente_manda_sobre_el_comparador(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        // CPNU nombra distinto el despacho, pero la publicación ya está asignada a esta instancia.
        $asignada = $this->instanciaSeguida('08001311001020240000300', 'JUZGADO DECIMO DE FAMILIA ORAL DE BARRANQUILLA');

        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $asignada);

        $this->directorio()->aprender();

        $this->assertSame(['JUZGADO DECIMO DE FAMILIA ORAL DE BARRANQUILLA' => self::PREF_FAM9], $this->prefijos());
    }

    public function test_sin_asignacion_aprende_con_el_comparador_cuando_coincide_uno_solo(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08001311000120240000400', self::FAM1);
        $civ = $this->instanciaSeguida('08758408900420240000500', self::CIV4);

        // Sin caso_publicacion, y otra quedó por_revisar (sin instancia).
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf');
        $pub = $this->publicacion('estado065 juzgado municipal - civil 004 soledad_26-11-2026 (1).pdf');
        DB::table('caso_publicacion')->insert([
            'publicacion_id' => $pub->id, 'caso_id' => $civ->caso_id, 'instancia_id' => null,
            'asignacion' => 'por_revisar', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(2, $this->directorio()->aprender());

        $this->assertSame([
            self::CIV4 => 'juzgado municipal - civil 004 soledad',
            self::FAM9 => self::PREF_FAM9,
        ], $this->prefijos());
        $this->assertSame([self::FAM1], $this->directorio()->sinPrefijo()->pluck('despacho_nombre')->all());
    }

    public function test_coincidencia_ambigua_no_se_vincula(): void
    {
        // Dos nombres de CPNU que el comparador no distingue: ante la duda, ninguno.
        $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        $this->instanciaSeguida('08758408900420240000600', 'JUZGADO 004 CIVIL MUNICIPAL DE ORALIDAD DE SOLEDAD');

        $this->publicacion('juzgado municipal - civil 004 soledad_26-11-2026 (1).pdf');

        $this->assertSame(0, $this->directorio()->aprender());
        $this->assertSame(0, DespachoPortal::count());
        $this->assertCount(2, $this->directorio()->sinPrefijo());
    }

    public function test_circuito_solo_se_omite_si_el_nombre_de_cpnu_no_trae_categoria(): void
    {
        // CPNU dice MUNICIPAL y el portal dice circuito: son despachos distintos.
        $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        $this->publicacion('juzgado de circuito - civil 004 soledad_26-11-2026 (1).pdf');

        $this->assertSame(0, $this->directorio()->aprender());
        $this->assertSame(0, DespachoPortal::count());
    }

    public function test_titulos_que_no_son_estados_se_ignoran(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->publicacion('AUTO ADMITE DEMANDA 2024-00001.pdf', $fam9);

        $this->assertSame(0, $this->directorio()->aprender());
        $this->assertSame(0, DespachoPortal::count());
    }

    public function test_con_varios_prefijos_para_un_despacho_gana_el_del_estado_mas_reciente(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->publicacion('juzgado 009 de familia barranquilla_15-05-2026 (1).pdf', $fam9);
        $this->publicacion('juzgado 009 de familia barranquilla_16-05-2026 (1).pdf', $fam9);
        $this->publicacion(self::PREF_FAM9.'_25-11-2026 (1).pdf', $fam9);

        $this->directorio()->aprender();

        $this->assertSame([self::FAM9 => self::PREF_FAM9], $this->prefijos());
    }

    public function test_nunca_sobrescribe_una_fila_manual(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        DespachoPortal::create(['despacho_nombre' => self::FAM9, 'prefijo_portal' => 'prefijo puesto a mano', 'origen' => 'manual']);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $fam9);

        $this->assertSame(0, $this->directorio()->aprender());

        $fila = DespachoPortal::sole();
        $this->assertSame('prefijo puesto a mano', $fila->prefijo_portal);
        $this->assertSame('manual', $fila->origen);
    }

    public function test_actualiza_una_fila_aprendida_y_completa_una_sin_prefijo(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $fam1 = $this->instanciaSeguida('08001311000120240000400', self::FAM1);
        DespachoPortal::create(['despacho_nombre' => self::FAM9, 'prefijo_portal' => 'prefijo viejo', 'origen' => 'aprendido']);
        DespachoPortal::create(['despacho_nombre' => self::FAM1, 'prefijo_portal' => null, 'origen' => null, 'sin_formato' => true]);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $fam9);
        $this->publicacion('juzgado de circuito - familia 001 barranquilla_26-11-2026 (1).pdf', $fam1);

        $this->assertSame(2, $this->directorio()->aprender());

        $this->assertSame([
            self::FAM1 => 'juzgado de circuito - familia 001 barranquilla',
            self::FAM9 => self::PREF_FAM9,
        ], $this->prefijos());
        $this->assertSame(['aprendido'], DespachoPortal::distinct()->pluck('origen')->all());
        $this->assertTrue(DespachoPortal::where('despacho_nombre', self::FAM1)->value('sin_formato')); // no lo toca
    }

    public function test_es_idempotente(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $fam9);
        $this->publicacion('juzgado municipal - civil 004 soledad_26-11-2026 (1).pdf');

        $this->assertSame(2, $this->directorio()->aprender());
        $antes = DespachoPortal::orderBy('id')->get()->toArray();

        Carbon::setTestNow('2026-11-26 16:00:00');
        $this->assertSame(2, $this->directorio()->aprender());

        $this->assertSame($antes, DespachoPortal::orderBy('id')->get()->toArray());
    }

    public function test_pendientes_cubre_solo_instancias_seguidas_con_seguimiento_activo(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08001311000920240000700', self::FAM9); // mismo despacho: una sola vez
        $civ = $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        // Otra instancia del caso, de una terminación que nadie sigue.
        $this->instancia($civ->caso_id, '08758408900420240000501', 'JUZGADO 001 CIVIL DEL CIRCUITO DE SOLEDAD');
        // Seguimiento terminado.
        $fin = $this->instanciaSeguida('08001311000120240000400', self::FAM1);
        Seguimiento::sinAislamiento()->where('caso_id', $fin->caso_id)->update(['activo_hasta' => '2026-11-20']);
        // Seguimiento que empieza mañana.
        $futuro = $this->instanciaSeguida('08001310300220240000800', 'JUZGADO 002 CIVIL DEL CIRCUITO DE BARRANQUILLA');
        Seguimiento::sinAislamiento()->where('caso_id', $futuro->caso_id)->update(['activo_desde' => '2026-11-27']);
        // Instancia seguida sin nombre de despacho (aún sin Detalle de CPNU).
        $this->instanciaSeguida('08001311001120240000900', null);

        DespachoPortal::create(['despacho_nombre' => self::FAM9, 'prefijo_portal' => self::PREF_FAM9, 'origen' => 'aprendido']);
        DespachoPortal::create(['despacho_nombre' => self::FAM1, 'prefijo_portal' => 'juzgado de circuito - familia 001 barranquilla', 'origen' => 'manual']);

        $pendientes = $this->directorio()->pendientes();

        $this->assertSame([self::CIV4, self::FAM9], $pendientes->pluck('despacho_nombre')->all());
        $this->assertNull($pendientes[0]->portal);
        $this->assertSame(self::PREF_FAM9, $pendientes[1]->portal?->prefijo_portal);
        $this->assertSame([self::CIV4], $this->directorio()->sinPrefijo()->pluck('despacho_nombre')->all());
    }

    public function test_comando_imprime_solo_conteos(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08001311000120240000400', self::FAM1);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $fam9);

        $this->artisan('procesalia:aprender-despachos')
            ->expectsOutput('Despachos con prefijo aprendido: 1.')
            ->expectsOutput('Despachos seguidos: 2; sin prefijo: 1.')
            ->doesntExpectOutputToContain('BARRANQUILLA')
            ->doesntExpectOutputToContain('barranquilla')
            ->assertSuccessful();
    }
}
