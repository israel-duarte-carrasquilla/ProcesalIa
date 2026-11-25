<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Events\ActuacionNueva;
use App\Events\InstanciaNueva;
use App\Events\PublicacionNueva;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Models\Caso;
use App\Recoleccion\ReconciliadorCaso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * cargaInicial en ActuacionNueva y PublicacionNueva: marca lo que llega en la primera carga
 * (el Plan 4 no avisará por eso). Viaja en el payload de la bandeja. Datos sintéticos.
 */
class CargaInicialTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const R00 = '05001310300120240000100';

    private CpnuFalso $cpnu;

    private PortalFalso $portal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([InstanciaNueva::class, ActuacionNueva::class, PublicacionNueva::class]);
        $this->cpnu = new CpnuFalso;
        $this->portal = new PortalFalso;
    }

    private function caso(): Caso
    {
        $org = $this->organizacionActiva();
        $this->seguir($org, $this->usuarioDe($org, Rol::AdminOrganizacion), self::R00);

        return Caso::where('radicado_base', substr(self::R00, 0, 21))->firstOrFail();
    }

    private function correr(Caso $caso, array $fuentes): void
    {
        app(ReconciliadorCaso::class)->recolectar($caso, $this->cpnu, $this->portal, $fuentes);
    }

    private function payloads(string $tipo): array
    {
        return DB::table('novedades_pendientes')->where('tipo', $tipo)->orderBy('id')->pluck('payload')
            ->map(fn ($p) => json_decode($p, true))->all();
    }

    public function test_actuaciones_de_una_instancia_creada_en_la_corrida_son_carga_inicial(): void
    {
        $caso = $this->caso();
        $this->cpnu->procesos[self::R00][] = CpnuFalso::nuevoProceso(1, self::R00);
        $this->cpnu->detalles[1] = CpnuFalso::nuevoDetalle(1, self::R00);
        $this->cpnu->actuaciones[1] = [
            CpnuFalso::nuevaActuacion(11, 'Auto Admite', '2026-05-10', '2026-05-11'),
            CpnuFalso::nuevaActuacion(12, 'Auto Ordena', '2026-05-14', '2026-05-16'),
        ];

        $this->correr($caso, ['cpnu']);
        Event::assertDispatchedTimes(ActuacionNueva::class, 2);
        Event::assertNotDispatched(ActuacionNueva::class, fn (ActuacionNueva $e) => $e->cargaInicial === false);

        // Una corrida después, en la misma instancia: ya no es carga inicial.
        $this->cpnu->procesos[self::R00][0] = CpnuFalso::nuevoProceso(1, self::R00, '2026-05-20');
        $this->cpnu->actuaciones[1][] = CpnuFalso::nuevaActuacion(13, 'Auto Requiere', '2026-05-20', '2026-05-20');
        $this->correr($caso, ['cpnu']);

        Event::assertDispatchedTimes(ActuacionNueva::class, 3);
        Event::assertDispatched(ActuacionNueva::class, fn (ActuacionNueva $e) => $e->cargaInicial === false);
        $this->assertSame([true, true, false], array_column($this->payloads(ActuacionNueva::class), 'cargaInicial'));
    }

    public function test_publicaciones_de_la_primera_corrida_del_portal_son_carga_inicial(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = [PortalFalso::resultado(5001, 'Providencia '.self::R00)];

        $this->correr($caso, ['portal']);
        Event::assertDispatched(PublicacionNueva::class, fn (PublicacionNueva $e) => $e->cargaInicial === true);

        $this->portal->resultados[self::R00][] = PortalFalso::resultado(5002, 'Estado '.self::R00);
        $this->correr($caso, ['portal']);

        Event::assertDispatchedTimes(PublicacionNueva::class, 2);
        $this->assertSame([true, false], array_column($this->payloads(PublicacionNueva::class), 'cargaInicial'));
    }

    public function test_si_la_primera_corrida_del_portal_fallo_la_siguiente_sigue_siendo_carga_inicial(): void
    {
        $caso = $this->caso();
        $this->portal->resultados[self::R00] = new ErrorFuente(ErrorFuente::HTTP, 'HTTP 503', 'portal');
        $this->correr($caso, ['portal']);

        $this->portal->resultados[self::R00] = [PortalFalso::resultado(5001, 'Providencia '.self::R00)];
        $this->correr($caso, ['portal']);

        $this->assertSame([true], array_column($this->payloads(PublicacionNueva::class), 'cargaInicial'));
    }

    public function test_payloads_viejos_sin_carga_inicial_se_reconstruyen_como_false(): void
    {
        $e = new PublicacionNueva(...json_decode('{"publicacionId":1,"casoId":2}', true));
        $this->assertFalse($e->cargaInicial);
        $a = new ActuacionNueva(...json_decode('{"actuacionId":1,"esFijacionEstado":true}', true));
        $this->assertFalse($a->cargaInicial);
    }
}
