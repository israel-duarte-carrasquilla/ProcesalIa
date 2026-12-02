<?php

namespace Tests\Feature\Recoleccion;

use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\TextoPdf;
use App\Jobs\CargaInicialCaso;
use App\Jobs\DescargarEstadoDespacho;
use App\Jobs\RecolectarLote;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\CatalogoDespacho;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\TurnoCargaInicial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Carga inicial de un caso nuevo (Plan 2c, Task 10): historial de CPNU y estados del portal (solo
 * las filas del caso), todo marcado cargaInicial, con tope de PDFs por corrida. Todo sintético.
 */
class CargaInicialCasoTest extends TestCase
{
    use EscenarioEstados, RefreshDatabase;

    /** El caso nuevo. */
    private const RAD_N = '08001311000920260055500';

    /** Otro caso seguido, del mismo juzgado. */
    private const RAD_O = '08001311000920260066600';

    /** Ajeno. */
    private const RAD_X = '08001311000920260077700';

    private const COD = '080013110009';

    private const TITULO = 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        $this->prepararEscenarioEstados();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class]);
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
        $this->app->instance(ClienteCpnu::class, $this->cpnu);
        $this->app->instance(ClientePortal::class, $this->portal);
        config(['fuentes.carga_inicial.activa' => true]);
        // Catálogo (portada del portal): el 009 de familia de Barranquilla.
        CatalogoDespacho::create(['codigo' => self::COD, 'nombre' => self::FAM9, 'municipio' => 'Barranquilla',
            'entidad' => 'Juzgado de circuito', 'especialidad' => 'Familia', 'fuente' => 'portal', 'activo' => true]
            + CatalogoDespacho::columnasDeCodigo(self::COD));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function casoNuevo(string $radicado = self::RAD_N): Caso
    {
        // Registrado con la carga inicial apagada: queda pendiente y cada prueba la corre.
        config(['fuentes.carga_inicial.activa' => false]);
        $seg = $this->seguir($this->org, $this->admin, $radicado);
        config(['fuentes.carga_inicial.activa' => true]);

        return Caso::findOrFail($seg->caso_id);
    }

    /** CPNU del radicado: una instancia del 009 de familia con una actuación del 17-11-2026. */
    private function cpnuCon(string $radicado = self::RAD_N, int $id = 1): void
    {
        $this->cpnu->procesos[$radicado][] = CpnuFalso::nuevoProceso($id, $radicado);
        $this->cpnu->detalles[$id] = CpnuFalso::nuevoDetalle($id, $radicado, self::COD, self::FAM9);
        $this->cpnu->actuaciones[$id] = [CpnuFalso::nuevaActuacion($id * 100 + 1, 'Auto Admite Demanda', '2026-11-17', '2026-11-17')];
    }

    /** @param list<array{0: string, 1: string, 2: string}> $filas */
    private function lineas(array $filas, string $numero = '168', string $encabezado = 'Miércoles, 18 De Noviembre De 2026'): array
    {
        return self::lineasEstado(self::JUZGADO_FAM9, $numero, $encabezado, $filas);
    }

    private function filasTipicas(): array
    {
        return [
            [self::RAD_N, '17/11/2026', 'AUTO ADMITE DEMANDA'],
            [self::RAD_O, '17/11/2026', 'AUTO REQUIERE'],
            [self::RAD_X, '17/11/2026', 'AUTO NIEGA'],
        ];
    }

    /** El portal devuelve este estado al buscar el radicado. */
    private function estadoEnPortal(int $id, array $lineas, string $titulo = self::TITULO, string $radicado = self::RAD_N): void
    {
        $this->portal->resultados[$radicado][] = PortalFalso::resultado($id, $titulo, '2026-11-18 07:10');
        $this->portal->pdfs[$id] = self::pdf($lineas);
    }

    /** Carga inicial de punta a punta (cola sync: el turno corre todas sus fases aquí). */
    private function correr(Caso $caso): void
    {
        DB::table('cargas_iniciales')->where('caso_id', $caso->id)->delete();
        CargaInicialCaso::solicitar([(int) $caso->id], manual: true);
        $this->assertSame(TurnoCargaInicial::HECHA, DB::table('cargas_iniciales')->where('caso_id', $caso->id)->value('estado'));
    }

    /** Con la cola falsa: toma el turno y devuelve el primer trabajo (fase completa). */
    private function iniciar(Caso $caso): CargaInicialCaso
    {
        Queue::fake([CargaInicialCaso::class]);
        CargaInicialCaso::solicitar([(int) $caso->id], manual: true);
        $job = $this->ultimaEncolada();
        Queue::fake([CargaInicialCaso::class]);

        return $job;
    }

    private function payloads(string $tipo): array
    {
        return DB::table('novedades_pendientes')->where('tipo', $tipo)->orderBy('id')->pluck('payload')
            ->map(fn ($p) => json_decode($p, true))->all();
    }

    // ------------------------------------------------------------------ de punta a punta

    public function test_carga_el_historial_de_cpnu_y_solo_las_filas_del_caso_de_sus_estados(): void
    {
        $otro = $this->instanciaSeguida(self::RAD_O, self::FAM9);
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, $this->lineas($this->filasTipicas()));
        $this->portal->resultados[self::RAD_N][] = PortalFalso::resultado(9002, 'Auto que admite la demanda '.self::RAD_N);

        $this->correr($caso);

        // CPNU: instancia y actuaciones.
        $instancia = Instancia::where('caso_id', $caso->id)->sole();
        $this->assertSame(self::RAD_N, $instancia->radicado);
        $this->assertSame(1, Actuacion::where('instancia_id', $instancia->id)->count());

        // Portal: el estado se leyó y solo se guardó la fila del caso nuevo.
        $pub = Publicacion::where('portal_file_entry_id', 9001)->sole();
        $this->assertNotNull($pub->estado_leido_at);
        $this->assertSame('2026-11-18', $pub->fecha_fijacion->toDateString());
        $this->assertSame('168', $pub->numero_estado);
        $this->assertTrue($pub->estado_lectura_parcial);
        $this->assertStringContainsString(self::RAD_O, (string) $pub->textoEstado());
        $this->assertSame(0, EstadoFila::where('radicado', self::RAD_O)->count());
        $this->assertSame(0, EstadoFila::where('radicado', self::RAD_X)->count());
        $this->assertSame(0, DB::table('caso_publicacion')->where('caso_id', $otro->caso_id)->count());

        $fila = EstadoFila::sole();
        $this->assertSame([(int) $caso->id, $instancia->id, '2026-11-18', '2026-11-17'],
            [(int) $fila->caso_id, (int) $fila->instancia_id, $fila->fecha_estado->toDateString(), $fila->fecha_auto->toDateString()]);
        // Resuelta tras CPNU: automatica, confirmada y vínculo alta (fijación cierta del estado).
        $this->assertSame(EstadoFila::AUTOMATICA, $fila->asignacion);
        $this->assertNotNull($fila->confirmada_cpnu_at);
        $vinculo = DB::table('actuacion_publicacion')->where('publicacion_id', $pub->id)->sole();
        $this->assertSame(['alta', 'estado_fila', $fila->id], [$vinculo->confianza, $vinculo->origen, (int) $vinculo->estado_fila_id]);
        $cp = DB::table('caso_publicacion')->where('publicacion_id', $pub->id)->where('caso_id', $caso->id)->sole();
        $this->assertSame([$instancia->id, 'automatica'], [(int) $cp->instancia_id, $cp->asignacion]);

        // Todo es carga inicial (el Plan 4 no avisa por el historial).
        $act = $this->payloads(ActuacionNueva::class);
        $pubs = $this->payloads(PublicacionNueva::class);
        $this->assertNotEmpty($act);
        $this->assertCount(2, $pubs);
        $this->assertSame([true], array_values(array_unique(array_column(array_merge($act, $pubs), 'cargaInicial'))));
        // Una sola descarga, y la providencia no se descarga.
        $this->assertSame(['descargar:9001'], $this->portal->llamadasDe('descargar'));
    }

    public function test_estado_cuyo_encabezado_es_de_otro_juzgado_queda_por_revisar(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        // Mismos 23 dígitos, publicado por un juzgado de ejecución (no es el de la instancia).
        $this->estadoEnPortal(9001, self::lineasEstado('Juzgado De Ejecucion - Familia 001 Barranquilla', '168',
            'Miércoles, 18 De Noviembre De 2026', [[self::RAD_N, '17/11/2026', 'AUTO ADMITE DEMANDA']]));

        $this->correr($caso);

        $fila = EstadoFila::sole();
        $this->assertNull($fila->instancia_id);
        $this->assertSame(EstadoFila::POR_REVISAR, $fila->asignacion);
    }

    public function test_un_estado_ya_leido_con_texto_no_se_descarga_otra_vez(): void
    {
        $lineas = $this->lineas($this->filasTipicas());
        $texto = (new TextoPdf)->extraer(self::pdf($lineas));
        Publicacion::create([
            'portal_file_entry_id' => 9001, 'titulo' => self::TITULO, 'tipo' => 'estado', 'numero_estado' => '168',
            'fecha_fijacion' => '2026-11-18', 'estado_leido_at' => now()->subDay(), 'url_pdf' => 'https://portal.test/documents/1/2/9001.pdf',
            'estado_texto' => Publicacion::comprimirTexto($texto),
        ]);
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, $lineas);

        $this->correr($caso);

        $this->assertSame([], $this->portal->llamadasDe('descargar'));
        $this->assertSame([self::RAD_N], EstadoFila::pluck('radicado')->all());
        $this->assertSame(EstadoFila::AUTOMATICA, EstadoFila::sole()->asignacion);
        // Ya estaba leído entero: no pasa a lectura parcial.
        $this->assertFalse(Publicacion::sole()->estado_lectura_parcial);
    }

    public function test_un_estado_leido_sin_texto_se_descarga_una_vez_y_guarda_el_texto(): void
    {
        Publicacion::create([
            'portal_file_entry_id' => 9001, 'titulo' => self::TITULO, 'tipo' => 'estado', 'numero_estado' => '168',
            'fecha_fijacion' => '2026-11-18', 'estado_leido_at' => now()->subDay(),
        ]);
        $lineas = $this->lineas([[self::RAD_N, '17/11/2026', 'AUTO ADMITE DEMANDA'], [self::RAD_O, '17/11/2026', 'AUTO REQUIERE']]);
        $a = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, $lineas);
        $this->correr($a);
        $this->assertSame(['descargar:9001'], $this->portal->llamadasDe('descargar'));
        $this->assertNotNull(Publicacion::sole()->estado_texto);

        // Otro caso nuevo del mismo estado: sale del texto guardado.
        $b = $this->casoNuevo(self::RAD_O);
        $this->cpnuCon(self::RAD_O, 2);
        $this->estadoEnPortal(9001, $lineas, radicado: self::RAD_O);
        $this->correr($b);

        $this->assertSame(['descargar:9001'], $this->portal->llamadasDe('descargar'));
        $this->assertSame([self::RAD_N, self::RAD_O], EstadoFila::orderBy('radicado')->pluck('radicado')->all());
    }

    public function test_estado_ilegible_queda_con_lectura_fallida_y_no_se_vuelve_a_bajar(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, ['Un documento escaneado sin formato de Justicia XXI']);

        $this->correr($caso);
        $this->correr($caso);

        $this->assertSame(['descargar:9001'], $this->portal->llamadasDe('descargar'));
        $this->assertNotNull(Publicacion::sole()->lectura_fallida_at);
        $this->assertSame(0, EstadoFila::count());
    }

    // ------------------------------------------------------------------ tope y continuaciones

    public function test_el_tope_de_pdfs_sigue_en_continuaciones_con_retraso(): void
    {
        config(['fuentes.carga_inicial.max_pdfs' => 2, 'fuentes.carga_inicial.espera_continuacion_s' => 120]);
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        for ($i = 1; $i <= 5; $i++) {
            $this->estadoEnPortal(9100 + $i, $this->lineas([[self::RAD_N, sprintf('%02d/11/2026', $i), "AUTO {$i}"]], (string) (100 + $i)), "ESTADO 10{$i} DE NOVIEMBRE 18 DEL 2026.pdf");
        }

        app()->call([$this->iniciar($caso), 'handle']);
        $siguiente = $this->ultimaEncolada();
        $this->assertSame(CargaInicialCaso::FASE_ESTADOS, $siguiente->fase);
        $this->assertSame([], $this->portal->llamadasDe('descargar'), 'la fase completa no baja PDFs');

        $descargas = [];
        for ($vuelta = 1; $vuelta <= 3; $vuelta++) {
            Queue::fake([CargaInicialCaso::class]);
            app()->call([$siguiente, 'handle']);
            $descargas[] = count($this->portal->llamadasDe('descargar'));
            if ($vuelta < 3) {
                $siguiente = $this->ultimaEncolada();
                $this->assertSame(CargaInicialCaso::FASE_ESTADOS, $siguiente->fase);
                $this->assertSame(120, (int) round(now()->diffInSeconds($siguiente->delay)));
            } else {
                Queue::assertNotPushed(CargaInicialCaso::class);
            }
        }

        $this->assertSame([2, 4, 5], $descargas);
        $this->assertSame(TurnoCargaInicial::HECHA, DB::table('cargas_iniciales')->value('estado'));
        $this->assertSame(5, EstadoFila::where('caso_id', $caso->id)->count());
        $this->assertSame(5, count(array_unique($this->portal->llamadasDe('descargar'))));
    }

    public function test_los_estados_esperan_a_que_cpnu_responda(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnu->procesos[self::RAD_N] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 502', 'cpnu', httpStatus: 502);
        $this->estadoEnPortal(9001, $this->lineas($this->filasTipicas()));

        $job = $this->iniciar($caso);
        Queue::fake([CargaInicialCaso::class, RecolectarLote::class]);
        app()->call([$job, 'handle']);
        // El seguimiento de CPNU va a la prioritaria (mecanismo de seguimientos de siempre).
        Queue::assertPushedOn('prioritaria', RecolectarLote::class, fn (RecolectarLote $j) => $j->prioritaria && $j->fuentes === ['cpnu']);
        $estados = $this->ultimaEncolada();
        Queue::fake([CargaInicialCaso::class]);
        app()->call([$estados, 'handle']);

        $this->assertSame([], $this->portal->llamadasDe('descargar'));
        $espera = $this->ultimaEncolada();
        $this->assertSame(CargaInicialCaso::FASE_ESTADOS, $espera->fase);
        $this->assertSame(CargaInicialCaso::ESPERA_FUENTES_MIN * 60, (int) round(now()->diffInSeconds($espera->delay)));
    }

    public function test_respeta_el_canal_unico_de_cpnu_sin_soltar_el_turno(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $job = $this->iniciar($caso);
        $ocupado = CanalCpnu::tomar(60);

        app()->call([$job, 'handle']);

        $this->assertSame([], $this->cpnu->llamadas);
        $otra = $this->ultimaEncolada();
        $this->assertSame([CargaInicialCaso::FASE_COMPLETA, CargaInicialCaso::ESPERA_CEDE], [$otra->fase, (int) round(now()->diffInSeconds($otra->delay))]);
        $this->assertTrue(TurnoCargaInicial::tieneTurno((int) $caso->id, $otra->corridaId));
        CanalCpnu::soltar($ocupado);
    }

    public function test_la_lectura_de_estados_cede_el_portal_a_la_corrida_de_estados(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, $this->lineas($this->filasTipicas()));
        $job = $this->iniciar($caso);
        app()->call([$job, 'handle']); // fase completa
        $estados = $this->ultimaEncolada();
        $this->assertSame(CargaInicialCaso::FASE_ESTADOS, $estados->fase);
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'estados', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        $antes = count($this->portal->llamadas);

        Queue::fake([CargaInicialCaso::class]);
        app()->call([$estados, 'handle']);

        $this->assertSame($antes, count($this->portal->llamadas));
        $otra = $this->ultimaEncolada();
        $this->assertSame([CargaInicialCaso::FASE_ESTADOS, CargaInicialCaso::ESPERA_CEDE], [$otra->fase, (int) round(now()->diffInSeconds($otra->delay))]);
    }

    public function test_cede_el_canal_a_la_prioritaria_y_a_la_confirmacion(): void
    {
        config(['queue.default' => 'database']);
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        foreach (['prioritaria', 'recoleccion'] as $cola) {
            DB::table('jobs')->delete();
            DB::table('jobs')->insert(['queue' => $cola, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
                'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
            $job = $this->iniciar($caso);

            app()->call([$job, 'handle']);

            $this->assertSame([], $this->cpnu->llamadas, $cola);
            $this->assertSame(CargaInicialCaso::FASE_COMPLETA, $this->ultimaEncolada()->fase, $cola);
            DB::table('cargas_iniciales')->delete();
        }

        // Sin nadie esperando, corre; su tiempo en el canal va aparte de OTROS.
        DB::table('jobs')->delete();
        $this->cpnu->antesDeBuscar = fn () => Carbon::setTestNow(now()->addSeconds(40));
        app()->call([$this->iniciar($caso), 'handle']);
        $this->assertNotSame([], $this->cpnu->llamadas);
        $this->assertSame(40, CanalCpnu::usoEnHora(now(), CanalCpnu::CARGA_INICIAL));
        $this->assertSame(0, CanalCpnu::usoEnHora(now(), CanalCpnu::OTROS));
    }

    public function test_en_la_pausa_o_con_el_interruptor_apagado_devuelve_el_caso_sin_trabajar(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $job = $this->iniciar($caso);

        Carbon::setTestNow('2026-11-27 13:00:00'); // 08:00 Bogotá
        app()->call([$job, 'handle']);
        $this->assertSame([], $this->cpnu->llamadas);
        Queue::assertNotPushed(CargaInicialCaso::class);
        $this->assertSame(TurnoCargaInicial::PENDIENTE, DB::table('cargas_iniciales')->value('estado'));

        Carbon::setTestNow('2026-11-27 15:05:00'); // 10:05
        $this->assertSame((int) $caso->id, TurnoCargaInicial::siguiente());
        $job = $this->ultimaEncolada();
        Queue::fake([CargaInicialCaso::class]);
        config(['fuentes.carga_inicial.activa' => false]);
        app()->call([$job, 'handle']);
        $this->assertSame([], $this->cpnu->llamadas);
        $this->assertSame(TurnoCargaInicial::PENDIENTE, DB::table('cargas_iniciales')->value('estado'));
        $this->assertNull(TurnoCargaInicial::siguiente());
    }

    public function test_un_turno_recuperado_deja_sin_trabajo_al_trabajo_viejo(): void
    {
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $viejo = $this->iniciar($caso);
        // El worker murió con el trabajo en la cola: el turno se da por estancado y se retoma.
        DB::table('cargas_iniciales')->update(['en_curso_at' => now()->subMinutes(TurnoCargaInicial::ESTANCADO_MIN + 1)]);
        $this->assertSame((int) $caso->id, TurnoCargaInicial::siguiente());
        $nuevo = $this->ultimaEncolada();
        Queue::fake([CargaInicialCaso::class]);
        $this->assertNotSame($viejo->corridaId, $nuevo->corridaId);

        app()->call([$viejo, 'handle']);
        $this->assertSame([], $this->cpnu->llamadas, 'el viejo no trabaja');
        Queue::assertNotPushed(CargaInicialCaso::class);

        app()->call([$nuevo, 'handle']);
        $this->assertNotSame([], $this->cpnu->llamadas);
        $siguiente = $this->ultimaEncolada();
        $this->assertSame($siguiente->corridaId, DB::table('cargas_iniciales')->value('corrida_id'), 'la continuación lleva el turno');
        $this->assertTrue(TurnoCargaInicial::tieneTurno((int) $caso->id, $siguiente->corridaId));
        $this->assertFalse(TurnoCargaInicial::tieneTurno((int) $caso->id, $nuevo->corridaId));
    }

    // ------------------------------------------------------------------ lectura parcial

    public function test_la_corrida_de_estados_completa_un_estado_leido_parcialmente_sin_descargarlo(): void
    {
        Queue::fake([RecolectarLote::class]);
        $otro = $this->instanciaSeguida(self::RAD_O, self::FAM9);
        $juzgado = $this->despachoPortal(self::FAM9, self::PREF_FAM9, ['codigo' => self::COD]);
        $titulo = self::PREF_FAM9.'_18-11-2026 (1).pdf';
        $caso = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, $this->lineas($this->filasTipicas()), $titulo);
        $this->correr($caso);
        $this->assertTrue(Publicacion::sole()->estado_lectura_parcial);
        $this->assertSame(0, EstadoFila::where('radicado', self::RAD_O)->count());

        // Corrida de estados del juzgado: lo encuentra por su prefijo y lo lee del texto guardado.
        $this->portal->resultados['"'.self::PREF_FAM9.'_18-11-2026"'] = [PortalFalso::resultado(9001, $titulo, '2026-11-18 07:10')];
        app()->call([new DescargarEstadoDespacho($juzgado->id, '2026-11-18'), 'handle']);

        $this->assertSame(['descargar:9001'], $this->portal->llamadasDe('descargar'));
        $this->assertFalse(Publicacion::sole()->estado_lectura_parcial);
        $this->assertSame($otro->id, (int) EstadoFila::where('radicado', self::RAD_O)->sole()->instancia_id);
        $this->assertSame(1, EstadoFila::where('radicado', self::RAD_N)->count());
        Queue::assertPushedOn('prioritaria', RecolectarLote::class, fn (RecolectarLote $j) => in_array((int) $otro->caso_id, $j->casoIds, true));
    }

    public function test_la_corrida_de_estados_guarda_el_texto_comprimido(): void
    {
        Queue::fake([RecolectarLote::class]);
        $this->instanciaSeguida(self::RAD_O, self::FAM9);
        $juzgado = $this->despachoPortal(self::FAM9, self::PREF_FAM9);
        $titulo = self::PREF_FAM9.'_26-11-2026 (1).pdf';
        $this->portal->resultados['"'.self::PREF_FAM9.'_26-11-2026"'] = [PortalFalso::resultado(9005, $titulo, '2026-11-26 07:10')];
        $this->portal->pdfs[9005] = self::pdf(self::lineasEstado(self::JUZGADO_FAM9, '203', 'Jueves, 26 De Noviembre De 2026', [[self::RAD_O, '25/11/2026', 'AUTO X']]));

        app()->call([new DescargarEstadoDespacho($juzgado->id, '2026-11-26'), 'handle']);

        $pub = Publicacion::sole();
        $this->assertStringContainsString(self::RAD_O, (string) $pub->textoEstado());
        $this->assertStringNotContainsString(self::RAD_O, (string) $pub->getRawOriginal('estado_texto'), 'guardado comprimido');
        $this->assertArrayNotHasKey('estado_texto', $pub->toArray(), 'el texto no sale al serializar');
    }

    // ------------------------------------------------------------------ retención del texto

    /** Estado leído hace 200 días con texto guardado, ligado a los casos de $radicados (activo => seguimiento activo). */
    private function estadoConTexto(int $id, array $radicados): Publicacion
    {
        $pub = Publicacion::create(['portal_file_entry_id' => $id, 'titulo' => "e{$id}", 'tipo' => 'estado', 'estado_leido_at' => now()->subDays(200), 'estado_texto' => Publicacion::comprimirTexto("texto {$id}")]);
        foreach ($radicados as $rad => $activo) {
            $seg = $this->seguir($this->org, $this->admin, $rad);
            if (! $activo) {
                DB::table('seguimientos')->where('id', $seg->id)->update(['activo_hasta' => now('America/Bogota')->subDay()->toDateString()]);
            }
            DB::table('caso_publicacion')->insert(['publicacion_id' => $pub->id, 'caso_id' => $seg->caso_id, 'asignacion' => 'automatica', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $pub;
    }

    public function test_la_purga_conserva_el_texto_de_un_caso_activo_aunque_tenga_mas_de_120_dias(): void
    {
        $pub = $this->estadoConTexto(9301, ['05001310300120240000100' => true]);

        $this->artisan('procesalia:purgar-textos-estado')->assertSuccessful();

        $this->assertSame('texto 9301', $pub->refresh()->textoEstado());
    }

    public function test_la_purga_borra_el_texto_cuyo_unico_caso_ya_no_se_sigue(): void
    {
        $pub = $this->estadoConTexto(9302, ['05001310300120240000200' => false]);
        $suelto = Publicacion::create(['portal_file_entry_id' => 9303, 'titulo' => 's', 'tipo' => 'estado', 'estado_leido_at' => now(), 'estado_texto' => Publicacion::comprimirTexto('sin casos')]);

        $this->artisan('procesalia:purgar-textos-estado')->assertSuccessful();

        $this->assertNull($pub->refresh()->textoEstado());
        $this->assertNull($suelto->refresh()->textoEstado()); // sin ningún caso ligado
    }

    public function test_la_purga_conserva_el_texto_compartido_por_un_caso_activo_y_uno_inactivo(): void
    {
        $pub = $this->estadoConTexto(9304, ['05001310300120240000300' => false, '05001310300120240000400' => true]);

        $this->artisan('procesalia:purgar-textos-estado')->assertSuccessful();

        $this->assertSame('texto 9304', $pub->refresh()->textoEstado());
    }

    public function test_sin_guardar_texto_cada_caso_nuevo_vuelve_a_descargar(): void
    {
        config(['fuentes.estados.texto_guardar' => false]);
        $lineas = $this->lineas([[self::RAD_N, '17/11/2026', 'AUTO ADMITE DEMANDA'], [self::RAD_O, '17/11/2026', 'AUTO REQUIERE']]);
        $a = $this->casoNuevo();
        $this->cpnuCon();
        $this->estadoEnPortal(9001, $lineas);
        $this->correr($a);
        $this->assertNull(Publicacion::sole()->estado_texto);

        $b = $this->casoNuevo(self::RAD_O);
        $this->cpnuCon(self::RAD_O, 2);
        $this->estadoEnPortal(9001, $lineas, radicado: self::RAD_O);
        $this->correr($b);

        $this->assertSame(['descargar:9001', 'descargar:9001'], $this->portal->llamadasDe('descargar'));
        $this->assertSame([self::RAD_N, self::RAD_O], EstadoFila::orderBy('radicado')->pluck('radicado')->all());
    }

    private function ultimaEncolada(): CargaInicialCaso
    {
        $jobs = Queue::pushed(CargaInicialCaso::class);
        $this->assertNotEmpty($jobs);

        return $jobs->last();
    }
}
