<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\User;
use App\Recoleccion\BarridoMatutino;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** /plataforma/recolector: trabajos fallidos, último barrido y seguimientos. Sin radicados. Datos sintéticos. */
class RecolectorBarridoYSeguimientosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private const RADICADO = '05001310300120240000100';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-26 16:00:00', 'UTC')); // 11:00 en Bogotá
        config(['queue.default' => 'database']);
    }

    private function ver()
    {
        $u = User::factory()->create();
        $u->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        return $this->actingAs($u->refresh())->get('/plataforma/recolector');
    }

    private function fallido(string $cola, string $cuando): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => $cola,
            'payload' => json_encode(['displayName' => 'App\\Jobs\\RecolectarLote', 'radicado' => self::RADICADO]),
            'exception' => 'RuntimeException: fallo con '.self::RADICADO, 'failed_at' => $cuando,
        ]);
    }

    private function trabajo(string $displayName, int $disponible): void
    {
        DB::table('jobs')->insert(['queue' => 'recoleccion', 'attempts' => 0, 'available_at' => $disponible, 'created_at' => now()->getTimestamp(),
            'payload' => json_encode(['displayName' => $displayName, 'data' => ['command' => 'caso '.self::RADICADO]])]);
    }

    public function test_trabajos_fallidos_de_recoleccion_sin_payload(): void
    {
        $this->fallido('recoleccion', '2026-11-25 20:00:00');
        $this->fallido('recoleccion', '2026-11-26 14:30:00');
        $this->fallido('default', '2026-11-26 15:00:00');

        $this->ver()->assertOk()
            ->assertViewHas('fallidos', fn ($f) => $f['total'] === 2)
            ->assertSeeInOrder(['Trabajos de recolección fallidos', '2', 'Último fallo', '26/11/2026 09:30'])
            ->assertDontSee(self::RADICADO)
            ->assertDontSee('RuntimeException');
    }

    public function test_sin_trabajos_fallidos(): void
    {
        $this->ver()->assertOk()->assertSeeInOrder(['Trabajos de recolección fallidos', '0']);
    }

    public function test_ultimo_barrido_a_tiempo_y_tarde(): void
    {
        Cache::forever(BarridoMatutino::CLAVE_RESULTADO, [
            'fecha' => '2026-11-26', 'casos' => 167, 'consultados' => ['cpnu' => 160, 'portal' => 167],
            'faltan' => ['cpnu' => 7, 'portal' => 0], 'a_tiempo' => false, 'capacidad' => 360,
            'minutos_estimados' => 28, 'excede_capacidad' => false, 'verificado_at' => '2026-11-26T14:00:00+00:00',
        ]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Barrido matutino', '26/11/2026', 'Tarde'])
            ->assertSeeInOrder(['Consulta de Procesos', '160 de 167'])
            ->assertSeeInOrder(['Publicaciones Procesales', '167 de 167']);

        Cache::forever(BarridoMatutino::CLAVE_RESULTADO, ['a_tiempo' => true, 'consultados' => ['cpnu' => 167, 'portal' => 167], 'faltan' => ['cpnu' => 0, 'portal' => 0]] + Cache::get(BarridoMatutino::CLAVE_RESULTADO));
        $this->ver()->assertOk()->assertSeeInOrder(['Barrido matutino', '26/11/2026', 'A tiempo']);
    }

    public function test_barrido_que_no_cabe_en_una_hora(): void
    {
        Cache::forever(BarridoMatutino::CLAVE_RESULTADO, [
            'fecha' => '2026-11-26', 'casos' => 400, 'consultados' => ['cpnu' => 400, 'portal' => 400],
            'faltan' => ['cpnu' => 0, 'portal' => 0], 'a_tiempo' => true, 'capacidad' => 360,
            'minutos_estimados' => 67, 'excede_capacidad' => true, 'verificado_at' => '2026-11-26T14:00:00+00:00',
        ]);

        $this->ver()->assertOk()->assertSee('no caben en una hora');
    }

    public function test_sin_barrido_registrado(): void
    {
        $this->ver()->assertOk()->assertSee('Sin barrido registrado');
    }

    public function test_barrido_encolado_aun_sin_verificar(): void
    {
        Cache::forever(BarridoMatutino::CLAVE_DESPACHO, ['fecha' => '2026-11-26', 'despachado_at' => '2026-11-26T13:00:05+00:00', 'casos' => 167, 'lotes' => 56]);

        $this->ver()->assertOk()->assertSeeInOrder(['Barrido matutino', '26/11/2026 08:00', '167 casos en 56 lotes']);
    }

    public function test_seguimientos_pendientes_por_fuente(): void
    {
        $this->trabajo('RecolectarLote:seguimiento:cpnu', Carbon::parse('2026-11-26 16:10:00')->getTimestamp());
        $this->trabajo('RecolectarLote:seguimiento:cpnu', Carbon::parse('2026-11-26 16:05:00')->getTimestamp());
        $this->trabajo('RecolectarLote:seguimiento:portal', Carbon::parse('2026-11-26 16:20:00')->getTimestamp());
        $this->trabajo('App\\Jobs\\RecolectarLote', now()->getTimestamp());

        $this->ver()->assertOk()
            ->assertViewHas('lotesPendientes', 1)
            ->assertSeeInOrder(['Lotes de seguimiento pendientes', 'Consulta de Procesos', '2', '26/11/2026 11:05', 'Publicaciones Procesales', '1', '26/11/2026 11:20'])
            ->assertDontSee(self::RADICADO);
    }
}
