<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Jobs\RecolectarLote;
use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Instancia;
use App\Recoleccion\ConsultaCpnu;
use App\Recoleccion\ReconciliadorCaso;
use App\Recoleccion\RevisionTardias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Actuaciones que CPNU registra tarde con una fecha vieja. CPNU ordena la lista por fecha de la
 * actuación (verificado en producción el 02-12): la tardía queda debajo de la última conocida y no
 * cambia fechaUltimaActuacion. Datos sintéticos.
 */
class ActuacionesTardiasTest extends TestCase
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

    /** Arreglo en orden ascendente de fecha (la lista de CPNU es al revés). */
    private function cpnuCon(array $actuaciones, string $ultimaFecha): void
    {
        $this->cpnu->procesos[self::R00] = [CpnuFalso::nuevoProceso(1, self::R00, $ultimaFecha)];
        $this->cpnu->actuaciones[1] = $actuaciones;
    }

    private function correr(Caso $caso, bool $revisarPagina = false): void
    {
        // Fuera del refresco semanal (id módulo 7 = día): con MySQL los ids dependen de las pruebas previas.
        \App\Models\Instancia::query()->update(['refresco_completo_at' => now()]);
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, ['cpnu'], ligera: true, revisarPagina: $revisarPagina);
    }

    /** Caso con dos actuaciones viejas (la última del 20-11) ya guardadas. */
    private function guardado(): Caso
    {
        $caso = $this->caso();
        $this->cpnuCon([
            CpnuFalso::nuevaActuacion(10, 'Auto Admite', '2026-11-10', '2026-11-10', cons: 100),
            CpnuFalso::nuevaActuacion(12, 'Auto Requiere', '2026-11-20', '2026-11-20', cons: 120),
        ], '2026-11-20');
        $this->correr($caso);
        $this->assertSame(2, Actuacion::count());

        return $caso;
    }

    /** CPNU registra hoy (02-12) un auto del 15-11: queda entre las dos, debajo de la última conocida. */
    private function llegaTardia(string $ultimaFecha = '2026-11-20', array $mas = []): void
    {
        $this->cpnuCon([
            CpnuFalso::nuevaActuacion(10, 'Auto Admite', '2026-11-10', '2026-11-10', cons: 100),
            CpnuFalso::nuevaActuacion(11, 'Auto Tardio', '2026-11-15', '2026-12-02', cons: 130),
            CpnuFalso::nuevaActuacion(12, 'Auto Requiere', '2026-11-20', '2026-11-20', cons: 120),
            ...$mas,
        ], $ultimaFecha);
    }

    public function test_al_pedir_actuaciones_ve_la_tardia_que_queda_debajo_de_la_ultima_conocida(): void
    {
        $caso = $this->guardado();
        // Además llega una nueva de hoy: la fecha cambia y se piden actuaciones (como siempre).
        $this->llegaTardia('2026-12-02', [CpnuFalso::nuevaActuacion(13, 'Auto Fija Fecha', '2026-12-02', '2026-12-02', cons: 131)]);

        $this->correr($caso);

        $this->assertEqualsCanonicalizing([10, 11, 12, 13], Actuacion::pluck('cpnu_id_reg_actuacion')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(1, Actuacion::where('cpnu_id_reg_actuacion', 11)->count());
    }

    public function test_la_revision_ligera_de_dia_no_gasta_consultas_si_nada_cambio(): void
    {
        $caso = $this->guardado();
        $this->llegaTardia();
        $antes = count($this->cpnu->llamadasDe('actuaciones'));

        $this->correr($caso); // confirmación de día: una sola consulta (la búsqueda)

        $this->assertSame($antes, count($this->cpnu->llamadasDe('actuaciones')));
        $this->assertSame(0, Actuacion::where('cpnu_id_reg_actuacion', 11)->count());
    }

    public function test_el_lote_nocturno_lee_la_pagina_de_la_instancia_de_turno_y_guarda_la_tardia(): void
    {
        $caso = $this->guardado();
        $this->llegaTardia();
        $instancia = Instancia::firstOrFail();
        // Un día en que le toca a esta instancia.
        while (! RevisionTardias::toca($instancia)) {
            Carbon::setTestNow(now()->addDay());
        }

        $this->correr($caso, revisarPagina: true);

        $this->assertSame(1, Actuacion::where('cpnu_id_reg_actuacion', 11)->count());
        $this->assertSame([1, 12], end($this->cpnu->actuacionesDesde)); // una página, desde la última conocida
    }

    public function test_el_lote_nocturno_no_lee_la_pagina_si_no_es_su_turno(): void
    {
        $caso = $this->guardado();
        $this->llegaTardia();
        $instancia = Instancia::firstOrFail();
        while (RevisionTardias::toca($instancia)) {
            Carbon::setTestNow(now()->addDay());
        }
        $antes = count($this->cpnu->llamadasDe('actuaciones'));

        $this->correr($caso, revisarPagina: true);

        $this->assertSame($antes, count($this->cpnu->llamadasDe('actuaciones')));
    }

    public function test_la_tardia_guardada_sin_documento_lo_recibe_cuando_cpnu_lo_adjunta(): void
    {
        $caso = $this->guardado();
        $this->llegaTardia('2026-12-02', [CpnuFalso::nuevaActuacion(13, 'Auto Fija Fecha', '2026-12-02', '2026-12-02', cons: 131)]);
        $this->correr($caso); // guarda la tardía (11) sin documento
        $this->assertFalse(Actuacion::where('cpnu_id_reg_actuacion', 11)->value('con_documentos'));

        // Pasada la ventana de documento pendiente, CPNU adjunta el documento de la tardía (la
        // fecha no cambia): queda debajo de la referencia y la ve el lote nocturno de su turno.
        Carbon::setTestNow(now()->addDays(ConsultaCpnu::DIAS_DOCUMENTO_TARDIO + 1));
        while (! RevisionTardias::toca($caso->instancias()->first())) {
            Carbon::setTestNow(now()->addDay());
        }
        $this->cpnu->actuaciones[1][1] = CpnuFalso::nuevaActuacion(11, 'Auto Tardio', '2026-11-15', '2026-12-02', conDocumentos: true, cons: 130);
        $this->cpnu->documentos[11] = [new \App\Fuentes\Cpnu\DocumentoCpnu(9011, 'AutoTardio.pdf', null, 'PDF', null)];
        $this->correr($caso, revisarPagina: true);
        $this->assertSame([1, 13], end($this->cpnu->actuacionesDesde));

        $this->assertTrue(Actuacion::where('cpnu_id_reg_actuacion', 11)->value('con_documentos'));
        $this->assertContains('documentos:11', $this->cpnu->llamadas);
    }

    public function test_la_referencia_es_la_primera_de_la_lista_de_cpnu_no_la_de_mayor_consecutivo(): void
    {
        $caso = $this->guardado();
        $this->llegaTardia('2026-12-02', [CpnuFalso::nuevaActuacion(13, 'Auto Fija Fecha', '2026-12-02', '2026-12-02', cons: 129)]);
        $this->correr($caso);
        // Sin documentos pendientes (si no, la referencia baja a propósito para volver a listarlas).
        Actuacion::query()->update(['con_documentos' => true]);
        // La tardía (11) tiene consecutivo 130 pero fecha vieja: la primera de la lista es la 13.
        $this->cpnuCon([
            CpnuFalso::nuevaActuacion(10, 'Auto Admite', '2026-11-10', '2026-11-10', cons: 100),
            CpnuFalso::nuevaActuacion(11, 'Auto Tardio', '2026-11-15', '2026-12-02', cons: 130),
            CpnuFalso::nuevaActuacion(12, 'Auto Requiere', '2026-11-20', '2026-11-20', cons: 120),
            CpnuFalso::nuevaActuacion(13, 'Auto Fija Fecha', '2026-12-02', '2026-12-02', cons: 129),
            CpnuFalso::nuevaActuacion(14, 'Auto Nuevo', '2026-12-03', '2026-12-03', cons: 140),
        ], '2026-12-03');
        Carbon::setTestNow(now()->addDay());

        $this->correr($caso);

        $this->assertSame([1, 13], end($this->cpnu->actuacionesDesde));
        $this->assertSame(1, Actuacion::where('cpnu_id_reg_actuacion', 14)->count());
    }

    public function test_el_lote_nocturno_lee_la_pagina_aunque_otra_instancia_del_radicado_cambie(): void
    {
        $caso = $this->guardado();
        $this->llegaTardia();
        $instancia = Instancia::firstOrFail();
        while (! RevisionTardias::toca($instancia)) {
            Carbon::setTestNow(now()->addDay());
        }
        $this->correr($caso); // revisión de día: la instancia queda revisada hace menos de 24 h
        // Aparece otra instancia del mismo radicado (otro despacho): ya no es "sin cambios".
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(2, self::R00, '2026-11-25');
        $this->cpnu->detalles[2] = CpnuFalso::nuevoDetalle(2, self::R00, cod: '050013103002');
        $this->cpnu->actuaciones[2] = [CpnuFalso::nuevaActuacion(20, 'Auto Avoca', '2026-11-25', '2026-11-25', cons: 10)];

        $this->correr($caso, revisarPagina: true);

        $this->assertSame(1, Actuacion::where('cpnu_id_reg_actuacion', 11)->count());
    }

    public function test_un_caso_sin_privacidad_conocida_no_entra_al_turno_nocturno(): void
    {
        $caso = $this->guardado();
        $instancia = Instancia::firstOrFail();
        while (! RevisionTardias::toca($instancia)) {
            Carbon::setTestNow(now()->addDay());
        }
        $this->assertSame([$caso->id], RevisionTardias::casosDeTurno([$caso->id]));

        // La revisión ligera solo mira instancias con es_privado = false: con null el lote no leería nada.
        $instancia->update(['es_privado' => null]);

        $this->assertSame([], RevisionTardias::casosDeTurno([$caso->id]));
    }

    public function test_el_seguimiento_de_un_lote_nocturno_sigue_leyendo_la_pagina(): void
    {
        Queue::fake();
        $lote = (new RecolectarLote([7], ['cpnu']))->para(RecolectarLote::TARDIAS);

        app(\App\Recoleccion\PlanificadorRecoleccion::class)->despacharSeguimiento([7], 'cpnu', now()->addMinutes(10), now(), lote: $lote);

        // Lee la página, pero sin propósito: no suelta claves de "lote pendiente" de lotes más nuevos.
        Queue::assertPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->esSeguimiento()
            && $j->proposito === null && $j->leePagina() && $j->ligera);
    }

    public function test_el_seguimiento_de_otros_lotes_no_hereda_el_proposito(): void
    {
        Queue::fake();
        foreach ([RecolectarLote::CONFIRMACION, RecolectarLote::POR_RADICADO] as $p) {
            app(\App\Recoleccion\PlanificadorRecoleccion::class)->despacharSeguimiento([7], 'cpnu', now()->addMinutes(10), now(), lote: (new RecolectarLote([7], ['cpnu']))->para($p));
            \Illuminate\Support\Facades\Cache::flush();
        }

        Queue::assertPushed(RecolectarLote::class, 2);
        Queue::assertNotPushed(RecolectarLote::class, fn (RecolectarLote $j) => $j->proposito !== null || $j->leePagina());
    }

    public function test_una_pendiente_de_documento_sin_fecha_no_obliga_a_pedir_toda_la_lista(): void
    {
        $caso = $this->guardado();
        // La 12 quedó sin fecha de actuación y sin documento, registrada hoy.
        Actuacion::where('cpnu_id_reg_actuacion', 12)->update(['fecha_actuacion' => null, 'con_documentos' => false, 'fecha_registro' => '2026-12-02']);
        $this->llegaTardia('2026-12-02', [CpnuFalso::nuevaActuacion(13, 'Auto Fija Fecha', '2026-12-02', '2026-12-02', cons: 131)]);

        $this->correr($caso);

        $this->assertSame([1, 10], end($this->cpnu->actuacionesDesde));
    }

    public function test_a_cada_instancia_le_toca_una_vez_cada_tres_dias(): void
    {
        $i = new Instancia;
        foreach ([30, 31, 32] as $id) {
            $i->id = $id;
            $dias = 0;
            for ($d = 0; $d < 9; $d++) {
                $dias += RevisionTardias::toca($i, now()->addDays($d)) ? 1 : 0;
            }
            $this->assertSame(3, $dias, "instancia {$id}");
        }
        // El turno cambia a medianoche de Bogotá, no de UTC.
        $this->assertSame(
            RevisionTardias::turno(Carbon::parse('2026-12-02 00:30', 'America/Bogota')),
            RevisionTardias::turno(Carbon::parse('2026-12-02 23:30', 'America/Bogota')),
        );
    }
}
