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
use Illuminate\Support\Facades\Log;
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
    private function publicacion(string $titulo, ?Instancia $asignada = null, string $tipo = 'estado'): Publicacion
    {
        $pub = Publicacion::create([
            'portal_file_entry_id' => ++$this->entrada,
            'titulo' => $titulo,
            'tipo' => $tipo,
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
        // Dos nombres de CPNU que el comparador no distingue, de despachos con códigos distintos:
        // ante la duda, ninguno.
        $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        $this->instanciaSeguida('08758408900520240000600', 'JUZGADO 004 CIVIL MUNICIPAL DE ORALIDAD DE SOLEDAD');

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

    public function test_circuito_no_se_omite_para_civil_sin_categoria(): void
    {
        $this->instanciaSeguida('08758408900420240000500', 'JUZGADO 004 CIVIL DE SOLEDAD');
        $this->publicacion('juzgado de circuito - civil 004 soledad_26-11-2026 (1).pdf');

        $this->assertSame(0, $this->directorio()->aprender());
    }

    public function test_circuito_se_omite_para_laboral_y_penal_especializado(): void
    {
        $this->instanciaSeguida('08001310500320240000100', 'JUZGADO 003 LABORAL DE BARRANQUILLA');
        $this->instanciaSeguida('08001310700120240000200', 'JUZGADO 001 PENAL ESPECIALIZADO DE BARRANQUILLA');
        $this->publicacion('juzgado de circuito - laboral 003 barranquilla_26-11-2026 (1).pdf');
        $this->publicacion('juzgado de circuito - penal especializado 001 barranquilla_26-11-2026 (1).pdf');

        $this->assertSame(2, $this->directorio()->aprender());
        $this->assertSame([
            'JUZGADO 001 PENAL ESPECIALIZADO DE BARRANQUILLA' => 'juzgado de circuito - penal especializado 001 barranquilla',
            'JUZGADO 003 LABORAL DE BARRANQUILLA' => 'juzgado de circuito - laboral 003 barranquilla',
        ], $this->prefijos());
    }

    public function test_normaliza_el_nombre_al_guardar_y_al_buscar(): void
    {
        $sucio = "  JUZGADO 009   DE FAMILIA\tDE BARRANQUILLA ";
        $a = $this->instanciaSeguida('08001311000920240000100', $sucio);
        $this->instanciaSeguida('08001311000920240000700', self::FAM9);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $a);

        $this->assertSame(1, $this->directorio()->aprender());
        $this->assertSame([self::FAM9 => self::PREF_FAM9], $this->prefijos());

        $pendientes = $this->directorio()->pendientes();
        $this->assertSame([self::FAM9], $pendientes->pluck('despacho_nombre')->all());
        $this->assertSame(self::PREF_FAM9, $pendientes[0]->portal?->prefijo_portal);
    }

    public function test_colision_de_nombre_unico_se_omite_y_se_registra(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Imita la intercalación sin mayúsculas de MySQL/MariaDB.
            DB::statement('DROP INDEX despachos_portal_despacho_nombre_unique');
            DB::statement('CREATE UNIQUE INDEX despachos_portal_despacho_nombre_unique ON despachos_portal (despacho_nombre COLLATE NOCASE)');
        }
        Log::spy();
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $civ = $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        DespachoPortal::create(['despacho_nombre' => mb_strtolower(self::FAM9), 'prefijo_portal' => 'otro', 'origen' => 'aprendido']);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $fam9);
        $this->publicacion('juzgado municipal - civil 004 soledad_26-11-2026 (1).pdf', $civ);

        $this->assertSame(1, $this->directorio()->aprender());

        $this->assertSame('otro', DespachoPortal::where('despacho_nombre', mb_strtolower(self::FAM9))->value('prefijo_portal'));
        $this->assertSame('juzgado municipal - civil 004 soledad', DespachoPortal::where('despacho_nombre', self::CIV4)->value('prefijo_portal'));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_radicados_sin_instancia_se_revisan_por_radicado(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->seguir($this->org, $this->admin, '08001311000920240000200'); // sin instancia aún
        $fin = $this->seguir($this->org, $this->admin, '08001311000920240000300');
        Seguimiento::sinAislamiento()->whereKey($fin->id)->update(['activo_hasta' => '2026-11-20']);

        $this->assertSame(['08001311000920240000200'], $this->directorio()->radicadosSinDespacho()->all());
    }

    public function test_radicados_con_instancia_sin_nombre_de_despacho_se_revisan_por_radicado(): void
    {
        $this->instanciaSeguida('08001311000920240000100', null);
        $this->instanciaSeguida('08001311000920240000200', '   ');
        $conNombre = $this->instanciaSeguida('08001311000920240000300', self::FAM9);
        // Otra instancia del mismo radicado (otro despacho) sin nombre: también.
        Instancia::create(['caso_id' => $conNombre->caso_id, 'radicado' => '08001311000920240000300', 'cod_despacho' => '080012213000', 'despacho_nombre' => null]);
        $this->instanciaSeguida('08001311000920240000400', self::FAM9);
        // Instancia sin nombre de una terminación que nadie sigue: no.
        $this->instancia($conNombre->caso_id, '08001311000920240000301', null);

        $this->assertSame(
            ['08001311000920240000100', '08001311000920240000200', '08001311000920240000300'],
            $this->directorio()->radicadosSinDespacho()->all(),
        );
    }

    public function test_titulos_que_no_son_estados_se_ignoran(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->publicacion('AUTO ADMITE DEMANDA 2024-00001.pdf', $fam9);

        $this->assertSame(0, $this->directorio()->aprender());
        $this->assertSame(0, DespachoPortal::count());
    }

    public function test_gana_el_prefijo_mas_frecuente_de_los_ultimos_60_dias_y_guarda_los_alternos(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        // Fuera de la ventana (antes del 2026-09-27): no cuentan, aunque sean muchos.
        foreach (['10-05-2026', '11-05-2026', '12-05-2026', '13-05-2026'] as $f) {
            $this->publicacion("juzgado 009 de familia barranquilla_{$f} (1).pdf", $fam9);
        }
        foreach (['02-10-2026', '20-10-2026', '24-11-2026'] as $f) {
            $this->publicacion(self::PREF_FAM9."_{$f} (1).pdf", $fam9);
        }
        // Un título raro, el más reciente, no desplaza al frecuente.
        $this->publicacion('juzgado de circuito - familia 009 barranquilla - oral_26-11-2026 (1).pdf', $fam9);

        $this->directorio()->aprender();

        $fila = DespachoPortal::sole();
        $this->assertSame(self::PREF_FAM9, $fila->prefijo_portal);
        $this->assertSame(['juzgado de circuito - familia 009 barranquilla - oral'], $fila->prefijos_alternos);
    }

    public function test_en_empate_gana_el_mas_reciente_y_los_alternos_son_tres_como_maximo(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->publicacion('prefijo a juzgado 009 familia barranquilla_01-11-2026.pdf', $fam9);
        $this->publicacion('prefijo a juzgado 009 familia barranquilla_02-11-2026.pdf', $fam9);
        $this->publicacion('prefijo b juzgado 009 familia barranquilla_03-11-2026.pdf', $fam9);
        $this->publicacion('prefijo b juzgado 009 familia barranquilla_04-11-2026.pdf', $fam9);
        $this->publicacion('prefijo c juzgado 009 familia barranquilla_05-11-2026.pdf', $fam9);
        $this->publicacion('prefijo d juzgado 009 familia barranquilla_06-11-2026.pdf', $fam9);
        $this->publicacion('prefijo e juzgado 009 familia barranquilla_07-11-2026.pdf', $fam9);

        $this->directorio()->aprender();

        $fila = DespachoPortal::sole();
        $this->assertSame('prefijo b juzgado 009 familia barranquilla', $fila->prefijo_portal);
        $this->assertSame([
            'prefijo a juzgado 009 familia barranquilla',
            'prefijo e juzgado 009 familia barranquilla',
            'prefijo d juzgado 009 familia barranquilla',
        ], $fila->prefijos_alternos);
    }

    public function test_sin_alternos_queda_null(): void
    {
        $fam9 = $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', $fam9);

        $this->directorio()->aprender();

        $this->assertNull(DespachoPortal::sole()->prefijos_alternos);
    }

    public function test_solo_aprende_de_estados_o_de_titulos_con_etiqueta_de_estado(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08758408900420240000500', self::CIV4);
        $this->instanciaSeguida('08001311000120240000400', self::FAM1);

        // Clasificada como otro, pero sin etiqueta de estado: no.
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf', null, 'otro');
        // Clasificada como otro, con etiqueta de estado: sí (la clasificación falló).
        $this->publicacion('estado 12 juzgado municipal - civil 004 soledad_26-11-2026 (1).pdf', null, 'otro');
        // Traslados y autos nunca, aunque digan estado en el tipo.
        $this->publicacion('traslado juzgado de circuito - familia 001 barranquilla_26-11-2026.pdf');
        $this->publicacion('auto juzgado de circuito - familia 001 barranquilla_26-11-2026.pdf', null, 'providencia');

        $this->assertSame(1, $this->directorio()->aprender());
        $this->assertSame([self::CIV4 => 'juzgado municipal - civil 004 soledad'], $this->prefijos());
    }

    public function test_titulo_de_tribunal_con_fecha_larga(): void
    {
        $sala = $this->instanciaSeguida('08001221300020240000100', 'TRIBUNAL SUPERIOR SALA CIVIL FAMILIA DE BARRANQUILLA');
        $this->publicacion('Estado No. 96 De Martes, 16 De Noviembre De 2026 tribunal superior sala civil-familia_16-11-2026.pdf', $sala);

        $this->directorio()->aprender();

        $this->assertSame(['TRIBUNAL SUPERIOR SALA CIVIL FAMILIA DE BARRANQUILLA' => 'tribunal superior sala civil-familia'], $this->prefijos());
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
    // ------------------------------------------------- "familia 009" (producción, 2026-11-26)

    /**
     * Causa: los candidatos del comparador son los nombres DISTINTOS de despacho de todas las
     * instancias. CPNU escribe el mismo juzgado de dos maneras (aquí con "DE ORALIDAD", que el
     * comparador ignora): dos candidatos para un prefijo → ambiguo → ninguno. "familia 001" tenía
     * una sola forma y sí se vinculó. Mismo código de despacho = mismo juzgado: se vinculan todas.
     */
    public function test_familia_009_con_dos_formas_del_mismo_nombre_y_mismo_codigo_se_vincula(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08001311000920240000200', 'JUZGADO 009 DE FAMILIA DE ORALIDAD DE BARRANQUILLA');
        $this->instanciaSeguida('08001311000120240000400', self::FAM1);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf');
        $this->publicacion('juzgado de circuito - familia 001 barranquilla_26-11-2026 (1).pdf');

        $this->assertSame(3, $this->directorio()->aprender());

        $this->assertSame([
            self::FAM1 => 'juzgado de circuito - familia 001 barranquilla',
            self::FAM9 => self::PREF_FAM9,
            'JUZGADO 009 DE FAMILIA DE ORALIDAD DE BARRANQUILLA' => self::PREF_FAM9,
        ], $this->prefijos());
        $this->assertSame('080013110009', DespachoPortal::where('despacho_nombre', self::FAM9)->value('codigo'));
        $this->assertCount(0, $this->directorio()->sinPrefijo());
    }

    /**
     * Segunda forma del mismo mecanismo: si otra instancia trae el nombre largo ("DEL CIRCUITO"),
     * la pasada estricta lo encontraba a él solo y el reintento sin "circuito" no corría: las
     * instancias con el nombre corto quedaban sin prefijo.
     */
    public function test_familia_009_con_nombre_largo_y_corto_del_mismo_codigo_vincula_los_dos(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08001311000920240000200', 'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA');
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf');

        $this->assertSame(2, $this->directorio()->aprender());

        $this->assertSame([
            self::FAM9 => self::PREF_FAM9,
            'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA' => self::PREF_FAM9,
        ], $this->prefijos());
    }

    public function test_formas_del_mismo_nombre_con_codigos_distintos_siguen_siendo_ambiguas(): void
    {
        $this->instanciaSeguida('08001311000920240000100', self::FAM9);
        $this->instanciaSeguida('08001311001920240000200', 'JUZGADO 009 DE FAMILIA DE ORALIDAD DE BARRANQUILLA');
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf');

        $this->assertSame(0, $this->directorio()->aprender());
        $this->assertSame(0, DespachoPortal::count());
    }

    public function test_nombre_largo_de_otro_codigo_gana_la_pasada_estricta_y_el_corto_se_ignora(): void
    {
        // Como antes: la pasada estricta manda; una forma corta con otro código no la vuelve ambigua.
        $this->instanciaSeguida('08001311000920240000100', 'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA');
        $this->instanciaSeguida('08001311001920240000200', self::FAM9);
        $this->publicacion(self::PREF_FAM9.'_26-11-2026 (1).pdf');

        $this->assertSame(1, $this->directorio()->aprender());
        $this->assertSame(['JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA' => self::PREF_FAM9], $this->prefijos());
    }
}
