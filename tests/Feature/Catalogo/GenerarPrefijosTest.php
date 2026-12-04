<?php

namespace Tests\Feature\Catalogo;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Enums\Rol;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Jobs\RecolectarLote;
use App\Models\CatalogoDespacho;
use App\Models\DespachoPortal;
use App\Models\IncidenteFuente;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\Publicacion;
use App\Models\Revision;
use App\Models\User;
use App\Presentacion\LectorEstadosRecolector;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\CorridaEstados;
use App\Recoleccion\DirectorioDespachos;
use App\Recoleccion\GeneradorPrefijos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\Feature\Recoleccion\PortalFalso;
use Tests\TestCase;

/**
 * Prefijos generados desde el catálogo y confirmados con la búsqueda exacta (portal simulado),
 * y juzgados sin prefijo posible (títulos sin nombre). Datos sintéticos.
 */
class GenerarPrefijosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const COD = '080013110009';

    private const NOMBRE = 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA';

    private const PREF = 'juzgado de circuito - familia 009 barranquilla';

    private const COD_CALI = '760013110006';

    private const CALI = 'JUZGADO 006 DE FAMILIA DE CALI';

    private Organizacion $org;

    private User $admin;

    private PortalFalso $portal;

    private int $entrada = 7000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-26 15:00', 'America/Bogota')->utc());
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
        $this->portal = new PortalFalso;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seguida(string $radicado, string $nombre, string $cod): Instancia
    {
        $seg = $this->seguir($this->org, $this->admin, $radicado);

        return Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => $radicado, 'cod_despacho' => $cod, 'despacho_nombre' => $nombre]);
    }

    private function catalogo(string $cod, array $datos = []): void
    {
        CatalogoDespacho::create([
            'codigo' => $cod, 'nombre' => self::NOMBRE, 'fuente' => 'portal', 'activo' => true,
            'entidad' => 'JUZGADO DE CIRCUITO', 'especialidad' => 'FAMILIA', 'municipio' => 'BARRANQUILLA',
            ...CatalogoDespacho::columnasDeCodigo($cod), ...$datos,
        ]);
    }

    /** El portal responde a la búsqueda exacta de ese prefijo y día (Bogotá, Y-m-d) con ese título. */
    private function enPortal(string $prefijo, string $dia, ?string $titulo = null): void
    {
        $f = Carbon::createFromFormat('Y-m-d', $dia)->format('d-m-Y');
        $this->portal->resultados['"'.$prefijo.'_'.$f.'"'] = [PortalFalso::resultado(++$this->entrada, $titulo ?? "{$prefijo}_{$f} (1).pdf")];
    }

    /** La primera página de la búsqueda exacta sin fecha "<prefijo>" trae esos títulos. */
    private function enPortalSinFecha(string $prefijo, array $titulos, string $autor = 'Funcionario'): void
    {
        $this->portal->primeraPagina['"'.$prefijo.'"'] = array_map(
            fn (string $t) => PortalFalso::resultado(++$this->entrada, $t, autor: $autor), $titulos);
    }

    private function generar(int $limite = 30): array
    {
        return app(DirectorioDespachos::class)->generarPrefijos($this->portal, $limite);
    }

    public function test_confirma_el_candidato_con_la_busqueda_exacta_y_lo_guarda_como_generado(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        $this->enPortal(self::PREF, '2026-11-24');

        $r = $this->generar();

        $this->assertSame(1, $r['generados']);
        $this->assertSame(2 + 3, $r['busquedas']); // 2 sin fecha (nada) y 26, 25, 24: se detiene en el que lo confirma
        $f = DespachoPortal::sole();
        $this->assertSame([self::NOMBRE, self::COD, self::PREF, 'generado', false],
            [$f->despacho_nombre, $f->codigo, $f->prefijo_portal, $f->origen, $f->sin_prefijo_posible]);
        $this->assertNotNull($f->prefijo_generado_intento_at);
        $this->assertCount(0, app(DirectorioDespachos::class)->sinPrefijo());
        foreach ($this->portal->llamadasDe('buscar') as $l) {
            $this->assertMatchesRegularExpression('/^buscar:"[^"]+_\d{2}-\d{2}-\d{4}"$/', $l); // siempre la frase exacta
        }
    }

    public function test_confirma_con_una_sola_busqueda_sin_fecha(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        // Estado viejo (abril): ninguna búsqueda con fecha de los últimos días lo encontraría.
        $this->enPortalSinFecha(self::PREF, ['traslado 2024-00001.pdf', self::PREF.'_15-04-2026 (1).pdf']);

        $r = $this->generar();

        $this->assertSame(1, $r['generados']);
        $this->assertSame(1, $r['busquedas']);
        $this->assertSame(['pagina:"'.self::PREF.'"'], $this->portal->llamadas); // frase exacta, sin fecha
        $this->assertSame([self::PREF, 'generado'], [DespachoPortal::sole()->prefijo_portal, DespachoPortal::sole()->origen]);
    }

    public function test_sin_fecha_con_otro_prefijo_no_confirma_y_solo_respalda_el_candidato_sin_resultados(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        // El principal trae archivos del juzgado (sin su formato): no se busca con fecha. La variante
        // no trae nada: respaldo de 3 días con fecha.
        $this->enPortalSinFecha(self::PREF, [self::PREF.' anexo_15-04-2026 (1).pdf']);

        $r = $this->generar();

        $this->assertSame(0, $r['generados']);
        $this->assertSame(2 + 3, $r['busquedas']);
        $this->assertCount(2, $this->portal->llamadasDe('pagina'));
        $this->assertSame([], array_filter($this->portal->llamadasDe('buscar'), fn ($l) => str_contains($l, self::PREF.'_')));
    }

    public function test_si_la_busqueda_sin_fecha_trae_archivos_de_todos_los_candidatos_no_busca_con_fecha(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        // El juzgado sube un PDF por auto: la frase está en el índice, pero ningún título da el prefijo.
        $this->enPortalSinFecha(self::PREF, ['AutoDecretaMedidas2026-017.pdf']);
        $this->enPortalSinFecha('juzgado de circuito familia 009 barranquilla', ['AutoRechazaDemanda_2025-273.pdf']);

        $r = $this->generar();

        $this->assertSame([0, 2], [$r['generados'], $r['busquedas']]);
        $this->assertSame([], $this->portal->llamadasDe('buscar'));
    }

    public function test_sin_fecha_subido_por_otro_despacho_no_confirma(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        $this->enPortalSinFecha(self::PREF, [self::PREF.'_15-04-2026 (1).pdf'], 'JUZGADO 010 DE FAMILIA DE BARRANQUILLA');

        $this->assertSame(0, $this->generar()['generados']);
    }

    public function test_los_juzgados_con_candidatos_van_primero(): void
    {
        // "DESPACHO 001…" va antes por nombre, pero su código no está en el catálogo: sin candidatos.
        $this->seguida('08001315300320240000100', 'DESPACHO 001 - JUZGADO DE CIRCUITO - CIVIL - BARRANQUILLA', '080013153003');
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        $this->enPortalSinFecha(self::PREF, [self::PREF.'_15-04-2026 (1).pdf']);

        $r = $this->generar(1);

        $this->assertSame([1, 1, 0], [$r['juzgados'], $r['generados'], $r['sin_candidatos']]);
    }

    public function test_sin_tildes_y_con_la_variante_cuando_el_formato_principal_no_aparece(): void
    {
        $this->seguida('20013408900220240000100', 'JUZGADO 002 PROMISCUO MUNICIPAL DE AGUSTÍN CODAZZI', '200134089002');
        $this->catalogo('200134089002', ['entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'municipio' => 'AGUSTÍN CODAZZI']);
        $this->enPortal('juzgado municipal promiscuo 002 agustin codazzi', '2026-11-25');

        $r = $this->generar();

        $this->assertSame(1, $r['generados']);
        $this->assertSame(2 + 3 + 2, $r['busquedas']); // 2 sin fecha, 3 días del principal, 2 de la variante
        $this->assertSame('juzgado municipal promiscuo 002 agustin codazzi', DespachoPortal::sole()->prefijo_portal);
    }

    public function test_resultado_con_otro_prefijo_no_confirma(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        // La búsqueda trae un título de otro juzgado (no da el mismo prefijo).
        $this->enPortal(self::PREF, '2026-11-26', 'juzgado de circuito - familia 009 barranquilla anexo_26-11-2026 (1).pdf');

        $r = $this->generar();

        $this->assertSame(0, $r['generados']);
        $this->assertNull(DespachoPortal::sole()->prefijo_portal);
        $this->assertCount(1, app(DirectorioDespachos::class)->sinPrefijo());
    }

    public function test_con_el_portal_en_pausa_no_busca(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => now()->subHour()]);
        Http::fake();

        $this->artisan('procesalia:generar-prefijos')->expectsOutputToContain('incidente')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, DespachoPortal::count());
    }

    public function test_falla_de_la_busqueda_registra_el_intento_y_sigue_con_el_siguiente_juzgado(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->seguida('08001311000120240000200', 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA', '080013110001');
        $this->catalogo(self::COD);
        $this->catalogo('080013110001', ['nombre' => 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA']);
        // La búsqueda del 009 falla siempre; el 001 se confirma.
        $this->portal->resultados['"'.self::PREF.'_26-11-2026"'] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');
        $this->enPortal('juzgado de circuito - familia 001 barranquilla', '2026-11-26');

        $r = $this->generar();

        $this->assertTrue($r['error']);
        $this->assertSame(2, $r['juzgados']);
        $this->assertSame(1, $r['generados']);
        $fallido = DespachoPortal::where('codigo', self::COD)->sole();
        $this->assertNull($fallido->prefijo_portal);
        $this->assertSame(1, $fallido->prefijo_generado_fallos); // cuenta para la espera tras fallos
        $this->assertNotNull($fallido->prefijo_generado_intento_at); // ya no encabeza la cola
        $this->assertSame('juzgado de circuito - familia 001 barranquilla', DespachoPortal::where('codigo', '080013110001')->value('prefijo_portal'));

        // Al día siguiente, el que falló queda detrás de uno nunca intentado.
        Carbon::setTestNow(now()->addDay());
        $this->seguida('08001311000220240000300', 'JUZGADO 002 DE FAMILIA DE BARRANQUILLA', '080013110002');
        $this->catalogo('080013110002', ['nombre' => 'JUZGADO 002 DE FAMILIA DE BARRANQUILLA']);
        $this->portal->llamadas = [];
        $this->generar(1);
        $this->assertStringContainsString('familia 002', $this->portal->llamadas[0]);
    }

    public function test_varias_fallas_seguidas_detienen_la_corrida_sin_contarlas(): void
    {
        foreach (['001', '002', '003', '004'] as $i => $n) {
            $this->seguida('080013110'.$n.'20240000'.($i + 1).'00', "JUZGADO {$n} DE FAMILIA DE BARRANQUILLA", '080013110'.$n);
            $this->catalogo('080013110'.$n, ['nombre' => "JUZGADO {$n} DE FAMILIA DE BARRANQUILLA"]);
            $this->portal->primeraPagina['"juzgado de circuito - familia '.$n.' barranquilla"'] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');
        }

        $r = $this->generar();

        $this->assertTrue($r['error']);
        $this->assertSame(GeneradorPrefijos::ERRORES_SEGUIDOS_MAX, $r['juzgados']);
        $this->assertCount(GeneradorPrefijos::ERRORES_SEGUIDOS_MAX, $this->portal->llamadas);
        // Caída del portal: esas fallas no cuentan para la espera de ningún juzgado.
        $this->assertSame(0, DespachoPortal::whereNotNull('prefijo_generado_intento_at')->count());
        $this->assertSame(0, (int) DespachoPortal::sum('prefijo_generado_fallos'));
    }

    public function test_tres_juzgados_que_siempre_fallan_no_bloquean_al_cuarto(): void
    {
        foreach (['001', '002', '003', '004'] as $i => $n) {
            $this->seguida('080013110'.$n.'20240000'.($i + 1).'00', "JUZGADO {$n} DE FAMILIA DE BARRANQUILLA", '080013110'.$n);
            $this->catalogo('080013110'.$n, ['nombre' => "JUZGADO {$n} DE FAMILIA DE BARRANQUILLA"]);
        }
        $this->portal->alBuscar = function (string $q) {
            if (preg_match('/familia 00[123] /', $q) === 1) {
                throw new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');
            }
        };

        $this->generar(); // 001, 002 y 003 fallan: se detiene sin contarlas
        $this->assertSame(0, (int) DespachoPortal::sum('prefijo_generado_fallos'));

        Carbon::setTestNow(now()->addDay());
        $this->portal->llamadas = [];
        $r = $this->generar();

        $this->assertStringContainsString('familia 004', $this->portal->llamadas[0]); // el probado hace más tiempo: nunca
        $this->assertSame(4, $r['juzgados']);
    }

    public function test_fallas_sueltas_entre_juzgados_que_responden_si_cuentan(): void
    {
        foreach (['001', '002', '003'] as $i => $n) {
            $this->seguida('080013110'.$n.'20240000'.($i + 1).'00', "JUZGADO {$n} DE FAMILIA DE BARRANQUILLA", '080013110'.$n);
            $this->catalogo('080013110'.$n, ['nombre' => "JUZGADO {$n} DE FAMILIA DE BARRANQUILLA"]);
        }
        // 001 y 002 fallan; 003 responde (sin resultados): las dos fallas no son una caída.
        foreach (['001', '002'] as $n) {
            $this->portal->resultados['"juzgado de circuito - familia '.$n.' barranquilla_26-11-2026"'] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');
        }

        $r = $this->generar();

        $this->assertSame(3, $r['juzgados']);
        $this->assertSame([1, 1, 1], DespachoPortal::orderBy('codigo')->pluck('prefijo_generado_fallos')->map(fn ($v) => (int) $v)->all());
    }

    public function test_limite_y_rotacion_por_el_intento_mas_viejo(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->seguida('08001311000120240000200', 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA', '080013110001');
        $this->catalogo(self::COD);
        $this->catalogo('080013110001');

        $this->assertSame(1, $this->generar(1)['juzgados']);
        $primero = DespachoPortal::sole()->despacho_nombre;
        Carbon::setTestNow(now()->addMinute());
        $this->generar(1);

        $this->assertSame(2, DespachoPortal::count());
        $this->assertNotSame($primero, DespachoPortal::orderByDesc('prefijo_generado_intento_at')->value('despacho_nombre'));
    }

    public function test_comando_con_limite_imprime_conteos(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        $this->enPortal(self::PREF, '2026-11-26');
        $this->app->instance(ClientePortal::class, $this->portal);

        $this->artisan('procesalia:generar-prefijos', ['--limite' => 5])
            ->expectsOutput('Juzgados intentados: 1; prefijos generados: 1; sin prefijo posible: 0; sin candidatos: 0; candidatos ambiguos descartados: 0; búsquedas: 3.')
            ->doesntExpectOutputToContain('barranquilla')
            ->assertSuccessful();
    }

    // ------------------------------------------- sin prefijo posible (títulos sin nombre)

    private function publicacionDelCaso(Instancia $i, string $titulo, bool $asignada = true): void
    {
        $pub = Publicacion::create(['portal_file_entry_id' => ++$this->entrada, 'titulo' => $titulo, 'tipo' => 'estado']);
        DB::table('caso_publicacion')->insert([
            'publicacion_id' => $pub->id, 'caso_id' => $i->caso_id, 'instancia_id' => $asignada ? $i->id : null,
            'asignacion' => $asignada ? 'automatica' : 'por_revisar', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_deteccion_juzgado_que_titula_sus_estados_sin_nombre(): void
    {
        $cali = $this->seguida('76001311000620249990100', self::CALI, self::COD_CALI);
        $this->catalogo(self::COD_CALI, ['nombre' => self::CALI, 'municipio' => 'CALI']);
        $this->publicacionDelCaso($cali, 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026 (1).pdf', asignada: false);
        // Otro juzgado con títulos normales y sin confirmación: no se marca.
        $fam9 = $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->publicacionDelCaso($fam9, 'traslado 012 '.self::PREF.'_20-11-2026 (1).pdf');

        $r = $this->generar();

        $this->assertSame(1, $r['sin_prefijo_posible']);
        $f = DespachoPortal::where('despacho_nombre', self::CALI)->sole();
        $this->assertTrue($f->sin_prefijo_posible);
        $this->assertSame('titulos_sin_nombre', $f->sin_prefijo_motivo);
        $this->assertSame(self::COD_CALI, $f->codigo);
        $this->assertFalse((bool) DespachoPortal::where('despacho_nombre', self::NOMBRE)->value('sin_prefijo_posible'));

        // Se ve en la página del recolector.
        $dir = app(LectorEstadosRecolector::class)->resumen()['directorio'];
        $this->assertSame(1, $dir['conteos'][LectorEstadosRecolector::SIN_PREFIJO_POSIBLE]);
        $this->assertSame(1, $dir['conteos'][LectorEstadosRecolector::SIN_PREFIJO]);

        // Si después aprende un prefijo (el juzgado cambió sus títulos), se limpia.
        $this->publicacionDelCaso($cali, 'juzgado de circuito - familia 006 cali_25-11-2026 (1).pdf');
        app(DirectorioDespachos::class)->aprender();
        $this->assertFalse(DespachoPortal::where('despacho_nombre', self::CALI)->sole()->sin_prefijo_posible);
    }

    public function test_ruta_por_radicado_en_cada_corrida_y_cobertura_de_las_9_50(): void
    {
        Queue::fake([RecolectarLote::class]);
        $cali = $this->seguida('76001311000620249990100', self::CALI, self::COD_CALI);
        DespachoPortal::create(['despacho_nombre' => self::CALI, 'codigo' => self::COD_CALI, 'sin_prefijo_posible' => true, 'sin_prefijo_motivo' => 'titulos_sin_nombre']);
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:00', 'America/Bogota')->utc());
        DB::table('seguimientos')->update(['created_at' => now(), 'updated_at' => now()]);

        $corrida = fn () => app(CorridaEstados::class)->ejecutar(Carbon::parse('2026-11-26', 'America/Bogota'));
        Carbon::setTestNow(Carbon::parse('2026-11-26 08:00', 'America/Bogota')->utc());
        $r = $corrida();
        $this->assertSame(1, $r->sinPrefijo);
        $this->assertSame(1, $r->porRadicado);
        // Task 11: CPNU (ligera) en recoleccion y el portal aparte, en la cola portal.
        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$cali->caso_id] && $j->fuentes === ['cpnu']);
        // A las 08:00 (ventana de la garantía) el caso sin portal desde las 08:00 va a la cola que el worker atiende primero.
        Queue::assertPushedOn('portal-ventana', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [$cali->caso_id] && $j->fuentes === ['portal']);

        // Hechos los lotes (CPNU y portal), la corrida siguiente lo vuelve a mandar por radicado.
        Cache::forget(RecolectarLote::clavePendiente(RecolectarLote::POR_RADICADO, $cali->caso_id));
        Cache::forget(RecolectarLote::clavePendiente(RecolectarLote::PORTAL, $cali->caso_id));
        foreach (['cpnu' => 'ok', 'portal' => 'sin_cambios'] as $fuente => $res) {
            Revision::create(['fuente' => $fuente, 'caso_id' => $cali->caso_id, 'inicio' => Carbon::parse('2026-11-26 08:10', 'America/Bogota')->utc(), 'resultado' => $res]);
        }
        Carbon::setTestNow(Carbon::parse('2026-11-26 09:00', 'America/Bogota')->utc());
        $this->assertSame(1, $corrida()->porRadicado);
        // Fix C1: CPNU ya se consultó hoy (08:10): solo el portal se repite.
        Queue::assertPushed(RecolectarLote::class, 3);
        // A las 09:00 ya tiene portal desde las 08:00 (08:10): va a la cola portal normal.
        $this->assertSame(['portal-ventana', 'portal'], Queue::pushed(RecolectarLote::class)->filter(fn (RecolectarLote $j) => $j->fuentes === ['portal'])->map(fn (RecolectarLote $j) => $j->queue)->values()->all());

        // Verificación de las 09:50: el juzgado cuenta aparte y el caso queda cubierto por radicado.
        Carbon::setTestNow(Carbon::parse('2026-11-26 09:50', 'America/Bogota')->utc());
        $v = app(BarridoMatutino::class)->verificar();
        $this->assertSame(1, $v['juzgados'][BarridoMatutino::SIN_PREFIJO_POSIBLE]);
        $this->assertSame(0, $v['juzgados'][BarridoMatutino::SIN_PREFIJO]);
        $this->assertSame([0, 1, 0], [$v['cubiertos_por_estado'], $v['cubiertos_por_radicado'], $v['sin_revisar']]);
    }
    // ------------------------------------------------- revisión: candidatos ambiguos y carga

    public function test_candidato_que_produce_otro_codigo_de_otro_departamento_se_descarta(): void
    {
        // "La Unión" existe en varios departamentos: el mismo título serviría a los dos juzgados.
        $this->seguida('76400408900120240000100', 'JUZGADO 001 PROMISCUO MUNICIPAL DE LA UNION', '764004089001');
        $this->catalogo('764004089001', ['entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'municipio' => 'LA UNIÓN']);
        $this->catalogo('524004089001', ['entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'municipio' => 'LA UNION']);
        $this->enPortal('juzgado municipal - promiscuo 001 la union', '2026-11-26');

        $r = $this->generar();

        $this->assertSame(0, $r['generados']);
        $this->assertSame(0, $r['busquedas']);
        $this->assertGreaterThan(0, $r['ambiguos']);
        $this->assertNull(DespachoPortal::sole()->prefijo_portal);
    }

    public function test_catalogo_inactivo_no_cuenta_ni_genera(): void
    {
        $this->seguida('76400408900120240000100', 'JUZGADO 001 PROMISCUO MUNICIPAL DE LA UNION', '764004089001');
        $this->catalogo('764004089001', ['entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'municipio' => 'LA UNION']);
        $this->catalogo('524004089001', ['entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'municipio' => 'LA UNION', 'activo' => false]);
        $this->enPortal('juzgado municipal - promiscuo 001 la union', '2026-11-26');

        $this->assertSame(1, $this->generar()['generados']);

        // El propio despacho inactivo no genera.
        CatalogoDespacho::where('codigo', '764004089001')->update(['activo' => false]);
        DespachoPortal::query()->delete();
        $this->assertSame(1, $this->generar()['sin_candidatos']);
    }

    public function test_candidato_que_ya_tiene_otra_fila_de_otro_codigo_se_descarta(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        DespachoPortal::create(['despacho_nombre' => 'OTRO JUZGADO', 'codigo' => '080013110099', 'prefijo_portal' => 'otro', 'prefijos_alternos' => [self::PREF], 'origen' => 'aprendido']);
        $this->enPortal(self::PREF, '2026-11-26');

        $r = $this->generar();

        $this->assertSame(0, $r['generados']);
        $this->assertNull(DespachoPortal::where('despacho_nombre', self::NOMBRE)->value('prefijo_portal'));
    }

    public function test_subido_por_otro_despacho_no_confirma(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        $f = '26-11-2026';
        $this->portal->resultados['"'.self::PREF.'_'.$f.'"'] = [PortalFalso::resultado(1, self::PREF."_{$f} (1).pdf", autor: 'Juzgado 010 de Familia de Barranquilla')];
        $this->portal->resultados['"'.self::PREF.'_25-11-2026"'] = [PortalFalso::resultado(2, self::PREF.'_25-11-2026 (1).pdf', autor: 'Juzgado 009 Familia Barranquilla')];

        $r = $this->generar();

        $this->assertSame(1, $r['generados']);
        $this->assertSame(2 + 2, $r['busquedas']); // 2 sin fecha; el del 26 lo subió otro juzgado; el del 25, el suyo
    }

    public function test_presupuesto_de_busquedas_y_hora_limite(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->seguida('08001311000120240000200', 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA', '080013110001');
        $this->catalogo(self::COD);
        $this->catalogo('080013110001');

        $r = app(DirectorioDespachos::class)->generarPrefijos($this->portal, 30, null, 5);
        $this->assertTrue($r['presupuesto']);
        $this->assertSame(5, $r['busquedas']);
        $this->assertSame(0, $r['juzgados']);
        $this->assertNull(DespachoPortal::first()?->prefijo_generado_intento_at); // a medio probar: no cuenta

        // Hora límite: el reloj avanza con cada búsqueda y a las 06:50 se detiene.
        DespachoPortal::query()->delete();
        $this->portal->llamadas = [];
        Carbon::setTestNow(Carbon::parse('2026-11-26 06:48', 'America/Bogota')->utc());
        $this->portal->alBuscar = fn () => Carbon::setTestNow(now()->addSeconds(30));
        $r = app(DirectorioDespachos::class)->generarPrefijos($this->portal, 30, Carbon::parse('2026-11-26 06:50', 'America/Bogota'));
        $this->assertTrue($r['presupuesto']);
        $this->assertCount(4, $this->portal->llamadas);
        $this->assertTrue(now()->gte(Carbon::parse('2026-11-26 06:50', 'America/Bogota')));
    }

    public function test_la_tanda_programada_se_detiene_en_el_minuto_4_de_su_disparo(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->seguida('08001311000120240000200', 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA', '080013110001');
        $this->catalogo(self::COD);
        $this->catalogo('080013110001');
        $this->app->instance(ClientePortal::class, $this->portal);
        // Tanda de las 06:22 (cron atrasado): termina a las 06:24. Cada búsqueda tarda 30 s.
        Carbon::setTestNow(Carbon::parse('2026-11-26 06:22', 'America/Bogota')->utc());
        $this->portal->alBuscar = fn () => Carbon::setTestNow(now()->addSeconds(30));

        $this->artisan('procesalia:generar-prefijos', ['--tanda' => true])
            ->expectsOutputToContain('Se alcanzó la hora límite o el tope de búsquedas')
            ->assertSuccessful();

        $this->assertCount(4, $this->portal->llamadas);
    }

    public function test_tras_tres_fallos_se_reintenta_solo_cada_semana(): void
    {
        config(['fuentes.catalogo.generar_prefijos_fallos_max' => 3]);
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);

        $this->assertSame(2 + 6, $this->generar()['busquedas']); // 2 sin fecha + 3 días × 2 candidatos
        $this->assertSame(1, DespachoPortal::sole()->prefijo_generado_fallos);
        Carbon::setTestNow(now()->addDay());
        $this->assertSame(2 + 6, $this->generar()['busquedas']); // el reintento busca igual
        Carbon::setTestNow(now()->addDay());
        $this->generar();
        $this->assertSame(3, DespachoPortal::sole()->prefijo_generado_fallos);

        Carbon::setTestNow(now()->addDays(6));
        $this->assertSame(0, $this->generar()['juzgados']); // menos de una semana
        Carbon::setTestNow(now()->addDay());
        $this->enPortal(self::PREF, now('America/Bogota')->subDay()->isWeekend() ? now('America/Bogota')->previousWeekday()->toDateString() : now('America/Bogota')->subDay()->toDateString());
        $r = $this->generar();
        $this->assertSame(1, $r['juzgados']);
        $this->assertSame(1, $r['generados']);
        $this->assertSame(0, DespachoPortal::sole()->prefijo_generado_fallos);
    }

    public function test_sin_prefijo_posible_no_se_vuelve_a_buscar(): void
    {
        $this->seguida('08001311000920240000100', self::NOMBRE, self::COD);
        $this->catalogo(self::COD);
        DespachoPortal::create(['despacho_nombre' => self::NOMBRE, 'codigo' => self::COD, 'sin_prefijo_posible' => true, 'sin_prefijo_motivo' => 'titulos_sin_nombre']);

        $this->assertSame(0, $this->generar()['juzgados']);
        $this->assertSame([], $this->portal->llamadas);
    }

    public function test_codigo_provisional_genera_si_el_catalogo_nombra_el_mismo_juzgado(): void
    {
        $seg = $this->seguir($this->org, $this->admin, '08001311000920240000100');
        $i = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => '08001311000920240000100', 'cod_despacho' => self::COD,
            'cod_despacho_provisional' => true, 'despacho_nombre' => self::NOMBRE]);
        $this->catalogo(self::COD);
        $this->enPortal(self::PREF, '2026-11-26');

        $this->assertSame(1, $this->generar()['generados']);
        $f = DespachoPortal::sole();
        $this->assertSame(self::PREF, $f->prefijo_portal);
        $this->assertNull($f->codigo); // un código provisional nunca se guarda

        // El juzgado de radicación no es el que CPNU nombra (proceso trasladado): no genera.
        DespachoPortal::query()->delete();
        $i->update(['despacho_nombre' => 'JUZGADO 003 CIVIL MUNICIPAL DE SOLEDAD']);
        $r = $this->generar();
        $this->assertSame(0, $r['generados']);
        $this->assertSame(1, $r['sin_candidatos']);
    }

    // ------------------------------------------------------------------ juzgado confirmado sin fila (Task 9)

    private function seguidaConfirmada(string $radicado, string $cod, ?Organizacion $org = null): void
    {
        $org ??= $this->org;
        $por = $org->is($this->org) ? $this->admin : $this->usuarioDe($org, Rol::AdminOrganizacion);
        app(SeguirCaso::class)->ejecutar($org, $por, Radicado::desdeTexto($radicado), [], null, $cod);
    }

    public function test_codigo_confirmado_sin_fila_genera_prefijo_y_crea_la_fila_solo_al_confirmar(): void
    {
        // Sin instancia todavía: solo el juzgado confirmado al registrar.
        $this->seguidaConfirmada('08001311000420250033100', self::COD);
        $this->catalogo(self::COD);

        $r = $this->generar();
        $this->assertSame(1, $r['juzgados']);
        $this->assertSame(0, DespachoPortal::count()); // sin confirmar: ninguna fila

        Carbon::setTestNow(now()->addDay());
        $this->enPortal(self::PREF, '2026-11-27');
        $r = $this->generar();

        $this->assertSame(1, $r['generados']);
        $f = DespachoPortal::sole();
        $this->assertSame([self::NOMBRE, self::COD, self::PREF, 'generado'], [$f->despacho_nombre, $f->codigo, $f->prefijo_portal, $f->origen]);
        // El directorio ya vincula el caso por el código.
        $this->assertSame([self::NOMBRE], app(DirectorioDespachos::class)->pendientes()->pluck('despacho_nombre')->all());
    }

    public function test_codigo_confirmado_sin_fila_respeta_el_intento_anterior(): void
    {
        $this->seguidaConfirmada('08001311000420250033100', self::COD);
        $this->catalogo(self::COD);
        $this->seguida('08001311000120240000200', 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA', '080013110001');
        $this->catalogo('080013110001', ['nombre' => 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA']);

        $this->generar(1); // el 001 (por nombre) primero
        Carbon::setTestNow(now()->addMinute());
        $this->portal->llamadas = [];
        $this->generar(1); // luego el confirmado, nunca intentado
        $this->assertStringContainsString('familia 009', $this->portal->llamadas[0]);
        Carbon::setTestNow(now()->addMinute());
        $this->portal->llamadas = [];
        $this->generar(1); // vuelve al 001: el intento del confirmado quedó registrado
        $this->assertStringContainsString('familia 001', $this->portal->llamadas[0]);
    }

    public function test_confirmaciones_contradictorias_no_generan(): void
    {
        $this->seguidaConfirmada('08001311000420250033100', self::COD);
        $this->seguidaConfirmada('08001311000420250033100', '080013110001', $this->organizacionActiva('Otra'));
        $this->catalogo(self::COD);
        $this->catalogo('080013110001', ['nombre' => 'JUZGADO 001 DE FAMILIA DE BARRANQUILLA']);

        $this->assertSame(0, $this->generar()['juzgados']);
    }

    public function test_nombre_del_catalogo_que_choca_con_otra_fila(): void
    {
        $this->seguidaConfirmada('08001311000420250033100', self::COD);
        $this->catalogo(self::COD);
        // Fila de CPNU con el mismo nombre y otro código (otro juzgado): la nueva se distingue.
        DespachoPortal::create(['despacho_nombre' => self::NOMBRE, 'codigo' => '080013110109', 'prefijo_portal' => 'otro', 'origen' => 'aprendido']);
        $this->enPortal(self::PREF, '2026-11-26');

        $this->assertSame(1, $this->generar()['generados']);
        $nueva = DespachoPortal::where('codigo', self::COD)->sole();
        $this->assertSame(self::NOMBRE.' ['.self::COD.']', $nueva->despacho_nombre);
        $this->assertSame(self::PREF, $nueva->prefijo_portal);
        $this->assertSame('otro', DespachoPortal::where('codigo', '080013110109')->value('prefijo_portal'));
    }

    public function test_nombre_del_catalogo_de_una_fila_sin_codigo_la_reutiliza(): void
    {
        $this->seguidaConfirmada('08001311000420250033100', self::COD);
        $this->catalogo(self::COD);
        DespachoPortal::create(['despacho_nombre' => self::NOMBRE, 'origen' => 'aprendido']);
        $this->enPortal(self::PREF, '2026-11-26');

        $this->assertSame(1, $this->generar()['generados']);
        $f = DespachoPortal::sole();
        $this->assertSame([self::NOMBRE, self::COD, self::PREF], [$f->despacho_nombre, $f->codigo, $f->prefijo_portal]);
    }
}
