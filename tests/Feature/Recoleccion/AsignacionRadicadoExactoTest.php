<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\User;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * Regla del radicado exacto (Plan 2c, Task 10; dueño: que nada quede por revisar): lo que trae la
 * búsqueda por el radicado completo de un caso con UNA sola instancia seguida va a esa instancia
 * si el título o el extracto no nombran otro juzgado. Datos sintéticos.
 */
class AsignacionRadicadoExactoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const RAD = '08001311000920260077700';

    private const OTRO = '08001311000920260077701';

    private const FAM9 = 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA';

    private const PREF_FAM9 = 'juzgado de circuito - familia 009 barranquilla';

    private Organizacion $org;

    private User $admin;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class]);
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
        $this->portal = new PortalFalso;
    }

    private function caso(string $radicado = self::RAD): Caso
    {
        $seg = $this->seguir($this->org, $this->admin, $radicado);

        return Caso::findOrFail($seg->caso_id);
    }

    private function instancia(Caso $caso, string $radicado = self::RAD, ?string $nombre = self::FAM9, string $cod = '080013110009'): Instancia
    {
        return Instancia::create(['caso_id' => $caso->id, 'radicado' => $radicado, 'cod_despacho' => $cod, 'despacho_nombre' => $nombre]);
    }

    private function recolectarPortal(Caso $caso): void
    {
        app(ReconciliadorCaso::class)->recolectar($caso, new CpnuFalso, $this->portal, ['portal']);
    }

    private function asignacion(): array
    {
        $cp = DB::table('caso_publicacion')->sole();

        return [$cp->instancia_id === null ? null : (int) $cp->instancia_id, $cp->asignacion];
    }

    public function test_estado_sin_juzgado_en_el_titulo_va_a_la_unica_instancia(): void
    {
        $caso = $this->caso();
        $i = $this->instancia($caso);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(501, 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf')];

        $this->recolectarPortal($caso);

        $this->assertSame([$i->id, 'automatica'], $this->asignacion());
        $this->assertSame(self::RAD, DB::table('caso_publicacion')->value('radicado_busqueda'));
    }

    public function test_extracto_con_el_mismo_juzgado_tambien_se_asigna(): void
    {
        $caso = $this->caso();
        $i = $this->instancia($caso);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(502, 'ESTADO 170.pdf', extracto: 'Juzgado Noveno de Familia de Barranquilla')];

        $this->recolectarPortal($caso);

        $this->assertSame([$i->id, 'automatica'], $this->asignacion());
    }

    public function test_con_dos_instancias_queda_por_revisar(): void
    {
        $caso = $this->caso();
        $this->seguir($this->org, $this->admin, self::OTRO);
        $this->instancia($caso);
        $this->instancia($caso, self::OTRO);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(503, 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf')];

        $this->recolectarPortal($caso);

        $this->assertSame([null, 'por_revisar'], $this->asignacion());
    }

    public function test_dos_instancias_del_mismo_radicado_quedan_por_revisar(): void
    {
        $caso = $this->caso();
        $this->instancia($caso);
        $this->instancia($caso, self::RAD, 'JUZGADO 004 DE FAMILIA DE BARRANQUILLA', '080013110004');
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(504, 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf')];

        $this->recolectarPortal($caso);

        $this->assertSame([null, 'por_revisar'], $this->asignacion());
    }

    public function test_titulo_que_nombra_otro_juzgado_queda_por_revisar(): void
    {
        $caso = $this->caso();
        $this->instancia($caso);
        DespachoPortal::create(['despacho_nombre' => 'JUZGADO 004 CIVIL MUNICIPAL DE SOLEDAD', 'prefijo_portal' => 'juzgado municipal - civil 004 soledad', 'origen' => 'aprendido']);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(505, 'juzgado municipal - civil 004 soledad_18-11-2026 (1).pdf')];

        $this->recolectarPortal($caso);

        $this->assertSame([null, 'por_revisar'], $this->asignacion());
    }

    public function test_extracto_que_nombra_otro_juzgado_queda_por_revisar(): void
    {
        $caso = $this->caso();
        $this->instancia($caso);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(506, 'ESTADO 168.pdf', extracto: 'Juzgado Cuarto Civil Municipal de Soledad')];

        $this->recolectarPortal($caso);

        $this->assertSame([null, 'por_revisar'], $this->asignacion());
    }

    public function test_titulo_con_el_prefijo_de_su_juzgado_se_asigna(): void
    {
        $caso = $this->caso();
        $i = $this->instancia($caso);
        DespachoPortal::create(['despacho_nombre' => self::FAM9, 'prefijo_portal' => self::PREF_FAM9, 'origen' => 'aprendido']);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(507, self::PREF_FAM9.'_18-11-2026 (1).pdf')];

        $this->recolectarPortal($caso);

        $this->assertSame([$i->id, 'automatica'], $this->asignacion());
    }

    public function test_por_revisar_sin_instancia_se_asigna_cuando_cpnu_trae_la_unica(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(508, 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf')];
        $this->recolectarPortal($caso);
        $this->assertSame([null, 'por_revisar'], $this->asignacion());

        $cpnu = new CpnuFalso;
        $cpnu->procesos[self::RAD][] = CpnuFalso::nuevoProceso(1, self::RAD);
        $cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::RAD, '080013110009', self::FAM9);
        app(ReconciliadorCaso::class)->recolectar($caso, $cpnu, $this->portal, ['cpnu']);

        $i = Instancia::sole();
        $this->assertSame([$i->id, 'automatica'], $this->asignacion());
    }

    public function test_fila_vieja_sin_radicado_de_busqueda_se_asigna_si_el_caso_sigue_un_solo_radicado(): void
    {
        $caso = $this->caso();
        $i = $this->instancia($caso);
        $this->portal->resultados[self::RAD] = [PortalFalso::resultado(509, 'ESTADO 168 DE NOVIEMBRE 18 DEL 2026.pdf')];
        $this->recolectarPortal($caso);
        // Fila de antes de la regla: por_revisar y sin radicado_busqueda.
        DB::table('caso_publicacion')->update(['instancia_id' => null, 'asignacion' => 'por_revisar', 'radicado_busqueda' => null]);

        $this->recolectarPortal($caso);

        $this->assertSame([$i->id, 'automatica'], $this->asignacion());
    }
}
