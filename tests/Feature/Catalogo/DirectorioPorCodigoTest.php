<?php

namespace Tests\Feature\Catalogo;

use App\Enums\Rol;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\User;
use App\Recoleccion\CoincidenciaEstado;
use App\Recoleccion\DirectorioDespachos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Vínculo instancia → juzgado del directorio por código de despacho. Datos sintéticos. */
class DirectorioPorCodigoTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const COD = '080013110009';

    private const LARGO = 'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA';

    private const CORTO = 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA';

    private const PREF = 'juzgado de circuito - familia 009 barranquilla';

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

    private function seguida(string $radicado, ?string $nombre, string $cod = self::COD, bool $provisional = false): Instancia
    {
        $seg = $this->seguir($this->org, $this->admin, $radicado);

        return Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => $radicado, 'cod_despacho' => $cod,
            'cod_despacho_provisional' => $provisional, 'despacho_nombre' => $nombre]);
    }

    private function directorio(): DirectorioDespachos
    {
        return app(DirectorioDespachos::class);
    }

    public function test_nombre_distinto_con_el_mismo_codigo_cae_en_la_fila_del_codigo(): void
    {
        $a = $this->seguida('08001311000920240000100', self::CORTO);
        $b = $this->seguida('08001311000920240000200', null); // sin nombre aún
        DespachoPortal::create(['despacho_nombre' => self::LARGO, 'codigo' => self::COD, 'prefijo_portal' => self::PREF, 'origen' => 'generado']);

        $p = $this->directorio()->pendientes();
        $this->assertSame([self::LARGO], $p->pluck('despacho_nombre')->all());
        $this->assertSame(self::COD, $p[0]->codigo);
        $this->assertTrue($p[0]->tienePrefijo());
        $this->assertSame([$a->caso_id, $b->caso_id], $this->directorio()->casosDeDespacho(self::LARGO));
        $this->assertCount(0, $this->directorio()->radicadosSinDespacho());
        $this->assertCount(0, $this->directorio()->sinPrefijo());
    }

    public function test_codigo_provisional_no_vincula_por_codigo(): void
    {
        $this->seguida('08001311000920240000100', self::CORTO, provisional: true);
        $this->seguida('08001311000920240000200', null, provisional: true);
        DespachoPortal::create(['despacho_nombre' => self::LARGO, 'codigo' => self::COD, 'prefijo_portal' => self::PREF, 'origen' => 'generado']);

        $p = $this->directorio()->pendientes();
        $this->assertSame([self::CORTO], $p->pluck('despacho_nombre')->all());
        $this->assertNull($p[0]->codigo);
        $this->assertSame(['08001311000920240000200'], $this->directorio()->radicadosSinDespacho()->all());
    }

    public function test_fila_del_codigo_sin_prefijo_deja_el_vinculo_por_nombre(): void
    {
        $this->seguida('08001311000920240000100', self::CORTO);
        DespachoPortal::create(['despacho_nombre' => self::LARGO, 'codigo' => self::COD, 'origen' => 'generado']);
        DespachoPortal::create(['despacho_nombre' => self::CORTO, 'prefijo_portal' => self::PREF, 'origen' => 'aprendido']);

        $p = $this->directorio()->pendientes();
        $this->assertSame([self::CORTO], $p->pluck('despacho_nombre')->all());
        $this->assertSame(self::PREF, $p[0]->portal?->prefijo_portal);
        $this->assertSame(self::COD, $p[0]->codigo); // del código de la instancia
    }

    public function test_entre_filas_del_mismo_codigo_gana_la_manual(): void
    {
        $this->seguida('08001311000920240000100', 'OTRO NOMBRE');
        DespachoPortal::create(['despacho_nombre' => self::CORTO, 'codigo' => self::COD, 'prefijo_portal' => 'a', 'origen' => 'aprendido', 'ultimo_estado_fecha' => '2026-11-25']);
        DespachoPortal::create(['despacho_nombre' => self::LARGO, 'codigo' => self::COD, 'prefijo_portal' => 'b', 'origen' => 'manual']);

        $this->assertSame([self::LARGO], $this->directorio()->pendientes()->pluck('despacho_nombre')->all());
    }

    public function test_coincidencia_de_estado_por_codigo(): void
    {
        $i = $this->seguida('08001311000920240000100', 'NOMBRE QUE EL COMPARADOR NO RECONOCE');
        $otra = Instancia::create(['caso_id' => $i->caso_id, 'radicado' => $i->radicado, 'cod_despacho' => '080012213000', 'despacho_nombre' => 'TRIBUNAL X']);
        $juzgado = DespachoPortal::create(['despacho_nombre' => self::LARGO, 'codigo' => self::COD, 'prefijo_portal' => self::PREF, 'origen' => 'generado']);
        $c = new CoincidenciaEstado;

        $this->assertSame($i->id, $c->elegir(collect([$i, $otra]), $juzgado, 'texto sin juzgado')?->id);
        $this->assertTrue($c->juzgadoCoincide($i, self::PREF.'_26-11-2026 (1).pdf'));
        $this->assertFalse($c->juzgadoCoincide($otra, self::PREF.'_26-11-2026 (1).pdf'));
    }
}
