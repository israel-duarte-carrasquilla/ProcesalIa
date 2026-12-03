<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\User;
use App\Recoleccion\BarridoMatutino;
use App\Recoleccion\ConfirmacionContinua;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** /plataforma/recolector: trabajos fallidos, verificación de las 09:00, confirmación continua y seguimientos. Sin radicados. Datos sintéticos. */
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

    private function verificacion(array $cambios = []): void
    {
        Cache::forever(BarridoMatutino::CLAVE_RESULTADO, $cambios + [
            'fecha' => '2026-11-26', 'casos' => 167, 'cubiertos_por_estado' => 150, 'cubiertos_por_radicado' => 10,
            'sin_revisar' => 7, 'a_tiempo' => false, 'verificado_at' => '2026-11-26T14:00:00+00:00',
            'juzgados' => ['leido' => 20, 'sin_estado' => 5, 'prefijo_sin_resultados' => 1, 'sin_formato' => 2,
                'fallido' => 1, 'sin_consultar' => 0, 'sin_prefijo' => 3],
            'por_juzgado' => [],
        ]);
    }

    public function test_verificacion_de_las_9_a_tiempo_y_tarde(): void
    {
        $this->verificacion();

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Verificación 08:00–09:50', '26/11/2026', 'Tarde'])
            ->assertSeeInOrder(['Casos cubiertos', '160 de 167', 'por estado: 150', 'por radicado: 10', 'Sin revisar: 7'])
            ->assertSeeInOrder(['Estado leído', '20', 'Sin estado', '5', 'Sin formato', '2', 'Fallidos', '1', 'Sin prefijo', '3']);

        $this->verificacion(['cubiertos_por_radicado' => 17, 'sin_revisar' => 0, 'a_tiempo' => true]);
        $this->ver()->assertOk()->assertSeeInOrder(['Verificación 08:00–09:50', '26/11/2026', 'A tiempo']);
    }

    public function test_confirmacion_continua_con_deficit_de_capacidad(): void
    {
        Cache::forever(ConfirmacionContinua::CLAVE_RESULTADO, [
            'despachado_at' => '2026-11-26T15:30:00+00:00', 'habil' => true, 'horas' => 24, 'casos' => 7000,
            'necesarios' => 292, 'capacidad' => 153, 'segundos_por_caso' => 20.0, 'encolados' => 153, 'deficit' => 139,
        ]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Confirmación continua', '26/11/2026 10:30', '153 de 292 casos por hora'])
            ->assertSee('Capacidad insuficiente: faltan 139 casos por hora')
            ->assertDontSee('Actuaciones tardías'); // resultado anterior al cambio, o de día: sin la línea
    }

    public function test_confirmacion_de_noche_muestra_la_lectura_de_paginas(): void
    {
        Cache::forever(ConfirmacionContinua::CLAVE_RESULTADO, [
            'despachado_at' => '2026-11-26T06:30:00+00:00', 'habil' => true, 'horas' => 24, 'casos' => 7000,
            'necesarios' => 292, 'capacidad' => 500, 'segundos_por_caso' => 6.0, 'encolados' => 292, 'deficit' => 0,
            'tardias_por_leer' => 900, 'tardias_encoladas' => 208, 'tardias_pendientes' => 692,
        ]);

        $this->ver()->assertOk()
            ->assertSee('Actuaciones tardías: 208 casos leen su página de actuaciones (quedan 692 de turno esta noche).');
    }

    public function test_sin_verificacion_registrada(): void
    {
        $this->ver()->assertOk()->assertSee('Sin verificación registrada')->assertSee('Sin confirmación registrada');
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
