<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionActualizada;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Models\Caso;
use App\Models\Instancia;
use App\Models\Seguimiento;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** casos.ultima_revision_*, casos.ultima_novedad_at y seguimientos.ultima_novedad_reportada_at. Datos sintéticos. */
class FechasRevisionYNovedadTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private const R03 = '05001310300120240000103';

    private const T1 = '2026-05-18 13:00:00';

    private const T2 = '2026-05-19 14:00:00';

    private const T3 = '2026-05-20 15:00:00';

    private const T4 = '2026-05-21 16:00:00';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        // Los seguimientos empiezan el día anterior a T1 (radicadosSeguidos() usa activoHoy()).
        $this->travelTo(Carbon::parse('2026-05-17 15:00:00', 'UTC'));
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class, ActuacionActualizada::class]);
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
    }

    private function caso(string ...$radicados): Caso
    {
        $org = $this->organizacionActiva();
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        foreach ($radicados ?: [self::R00] as $r) {
            $this->seguir($org, $admin, $r);
        }

        return Caso::where('radicado_base', substr(self::R00, 0, 21))->firstOrFail();
    }

    private function correrEn(string $momento, Caso $caso, array $fuentes = ['cpnu', 'portal']): void
    {
        $this->travelTo(Carbon::parse($momento, 'UTC'));
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, $fuentes);
    }

    private function proceso(int $id = 1, string $radicado = self::R00, string $cod = '050013103001'): void
    {
        $this->cpnu->procesos[$radicado][] = CpnuFalso::nuevoProceso($id, $radicado);
        $this->cpnu->detalles[$id] = CpnuFalso::nuevoDetalle($id, $radicado, $cod);
    }

    private function fechas(Caso $caso): array
    {
        $c = $caso->fresh();
        $f = fn ($v) => $v?->copy()->utc()->format('Y-m-d H:i:s');

        return [
            'revision' => $f($c->ultima_revision_at),
            'cpnu' => $f($c->ultima_revision_cpnu_at),
            'portal' => $f($c->ultima_revision_portal_at),
            'novedad' => $f($c->ultima_novedad_at),
        ];
    }

    public function test_revision_exitosa_de_cada_fuente_actualiza_sus_columnas(): void
    {
        $caso = $this->caso();
        $this->proceso();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(206, 'Auto sintetico '.self::R00)];

        $this->correrEn(self::T1, $caso);

        $this->assertSame(['revision' => self::T1, 'cpnu' => self::T1, 'portal' => self::T1, 'novedad' => self::T1], $this->fechas($caso));
    }

    public function test_revision_sin_cambios_tambien_cuenta_como_revision(): void
    {
        $caso = $this->caso();

        $this->correrEn(self::T1, $caso);

        $this->assertSame(['revision' => self::T1, 'cpnu' => self::T1, 'portal' => self::T1, 'novedad' => null], $this->fechas($caso));
    }

    public function test_fuente_fallida_no_actualiza_su_columna(): void
    {
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00] = new ErrorFuente(ErrorFuente::RED, 'timeout');

        $this->correrEn(self::T1, $caso);

        $this->assertSame(['revision' => self::T1, 'cpnu' => null, 'portal' => self::T1, 'novedad' => null], $this->fechas($caso));

        // Luego CPNU responde y el portal falla.
        $this->cpnu->procesos = [];
        $this->portal->resultados[self::R00] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');

        $this->correrEn(self::T2, $caso);

        $this->assertSame(['revision' => self::T2, 'cpnu' => self::T2, 'portal' => self::T1, 'novedad' => null], $this->fechas($caso));
    }

    public function test_ambas_fuentes_fallidas_no_tocan_ninguna_revision(): void
    {
        $caso = $this->caso();
        $this->correrEn(self::T1, $caso);
        $this->cpnu->procesos[self::R00] = new ErrorFuente(ErrorFuente::RED, 'timeout');
        $this->portal->resultados[self::R00] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');

        $this->correrEn(self::T2, $caso);

        $this->assertSame(['revision' => self::T1, 'cpnu' => self::T1, 'portal' => self::T1, 'novedad' => null], $this->fechas($caso));
    }

    public function test_segunda_corrida_sin_novedades_deja_igual_la_ultima_novedad(): void
    {
        $caso = $this->caso();
        $this->proceso();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(206, 'Auto sintetico '.self::R00)];
        $this->correrEn(self::T1, $caso);

        $this->correrEn(self::T3, $caso);

        $this->assertSame(['revision' => self::T3, 'cpnu' => self::T3, 'portal' => self::T3, 'novedad' => self::T1], $this->fechas($caso));
    }

    public function test_cada_tipo_de_novedad_actualiza_la_ultima_novedad(): void
    {
        $caso = $this->caso(self::R00, self::R03);
        $this->proceso();
        $this->correrEn(self::T1, $caso);
        $this->assertSame(self::T1, $this->fechas($caso)['novedad'], 'instancia nueva');

        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        $this->correrEn(self::T2, $caso, ['cpnu']);
        $this->assertSame(self::T2, $this->fechas($caso)['novedad'], 'actuación nueva');

        $this->portal->resultados[self::R00] = [PortalFalso::resultado(206, 'Auto sintetico '.self::R00)];
        $this->correrEn(self::T3, $caso, ['portal']);
        $this->assertSame(self::T3, $this->fechas($caso)['novedad'], 'caso_publicacion nueva');

        $this->proceso(2, self::R03, '050012203000');
        $this->correrEn(self::T4, $caso, ['cpnu']);
        $this->assertSame(self::T4, $this->fechas($caso)['novedad'], 'segunda instancia nueva');
    }

    public function test_publicacion_existente_que_se_vincula_a_otro_caso_es_novedad_de_ese_caso(): void
    {
        $caso = $this->caso();
        $otroRad = '05001310300120240000999';
        $org = $this->organizacionActiva('Otra');
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), $otroRad);
        $otro = Caso::where('radicado_base', substr($otroRad, 0, 21))->firstOrFail();
        $estado = PortalFalso::resultado(206, 'ESTADO 047 juzgado_19-05-2026.pdf', '2026-05-18 09:17', self::R00.' '.$otroRad);
        $this->portal->resultados[self::R00] = [$estado];
        $this->correrEn(self::T1, $caso, ['portal']);
        $this->assertNull($this->fechas($otro)['novedad']);

        $this->portal->resultados[$otroRad] = [$estado];
        $this->correrEn(self::T2, $otro, ['portal']);

        $this->assertSame(self::T2, $this->fechas($otro)['novedad']);
        $this->assertSame(self::T1, $this->fechas($caso)['novedad']);
    }

    public function test_ultima_novedad_va_en_la_misma_transaccion_que_las_filas_nuevas(): void
    {
        Exceptions::fake();
        $caso = $this->caso();
        $this->proceso();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(206, 'Auto sintetico '.self::R00)];
        // Falla justo después de escribir ultima_novedad_at: todo lo de esa transacción se deshace.
        DB::listen(function (QueryExecuted $q) {
            if (str_contains($q->sql, 'ultima_novedad_at') && str_starts_with(strtolower($q->sql), 'update')) {
                throw new RuntimeException('falla tras marcar la novedad');
            }
        });

        $this->correrEn(self::T1, $caso);

        $this->assertSame(0, Instancia::count());
        $this->assertSame(0, DB::table('caso_publicacion')->count());
        $this->assertNull($this->fechas($caso)['novedad']);
    }

    public function test_las_fechas_nunca_retroceden(): void
    {
        $caso = $this->caso();
        $futuro = '2030-01-01 00:00:00';
        $caso->forceFill([
            'ultima_revision_at' => $futuro, 'ultima_revision_cpnu_at' => $futuro,
            'ultima_revision_portal_at' => $futuro, 'ultima_novedad_at' => $futuro,
        ])->save();
        $this->proceso();
        $this->cpnu->actuaciones[1] = [CpnuFalso::nuevaActuacion(11, 'Auto Ordena', '2026-05-14', '2026-05-16')];
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(206, 'Auto sintetico '.self::R00)];

        $this->correrEn(self::T1, $caso);

        $this->assertSame(['revision' => $futuro, 'cpnu' => $futuro, 'portal' => $futuro, 'novedad' => $futuro], $this->fechas($caso));
    }

    public function test_marcar_novedad_reportada_es_monotona_y_solo_de_ese_seguimiento(): void
    {
        $caso = $this->caso();
        $org = $this->organizacionActiva('Otra');
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), self::R00);
        [$a, $b] = Seguimiento::sinAislamiento()->where('caso_id', $caso->id)->orderBy('id')->get()->all();
        $valor = fn (Seguimiento $s) => Seguimiento::sinAislamiento()->find($s->id)->ultima_novedad_reportada_at?->copy()->utc()->format('Y-m-d H:i:s');

        $a->marcarNovedadReportada(Carbon::parse(self::T2, 'UTC'));
        $this->assertSame(self::T2, $valor($a));
        $this->assertSame(self::T2, $a->ultima_novedad_reportada_at->copy()->utc()->format('Y-m-d H:i:s'));

        $a->marcarNovedadReportada(Carbon::parse(self::T1, 'UTC'));
        $this->assertSame(self::T2, $valor($a));

        // Una hora de otra zona se guarda en UTC.
        $a->marcarNovedadReportada(Carbon::parse('2026-05-20 10:00:00', 'America/Bogota'));
        $this->assertSame(self::T3, $valor($a));

        $this->assertNull($valor($b));
    }
}
