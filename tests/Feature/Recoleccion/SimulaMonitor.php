<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Jobs\RecolectarLote;
use App\Models\User;
use App\Recoleccion\MonitorDisponibilidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreaEscenarios;

/**
 * Simula pasadas de procesalia:verificar-fuentes minuto a minuto (horas en Bogotá).
 * Fechas: 2026-11-25 miércoles hábil; 2026-11-28 sábado.
 */
trait SimulaMonitor
{
    use CreaEscenarios, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake([RecolectarLote::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function monitor(): MonitorDisponibilidad
    {
        return app(MonitorDisponibilidad::class);
    }

    /** Una pasada del comando: sonda (null = éxito) y avisos pendientes. */
    protected function minuto(string $bogota, ?string $error, string $fuente = 'cpnu'): void
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
        $this->monitor()->registrar($fuente, $error);
        $this->monitor()->procesarAvisos();
    }

    /** Solo revisa avisos (sin sonda nueva). */
    protected function soloAvisos(string $bogota): void
    {
        Carbon::setTestNow(Carbon::parse($bogota, 'America/Bogota')->utc());
        $this->monitor()->procesarAvisos();
    }

    /** $n fallos, uno por minuto desde $desde (Bogotá). */
    protected function fallos(string $desde, int $n, string $fuente = 'cpnu'): void
    {
        $t = Carbon::parse($desde, 'America/Bogota');
        for ($i = 0; $i < $n; $i++) {
            $this->minuto($t->copy()->addMinutes($i)->format('Y-m-d H:i:s'), 'red: sin conexión', $fuente);
        }
    }

    protected function exitos(string $desde, int $n, string $fuente = 'cpnu'): void
    {
        $t = Carbon::parse($desde, 'America/Bogota');
        for ($i = 0; $i < $n; $i++) {
            $this->minuto($t->copy()->addMinutes($i)->format('Y-m-d H:i:s'), null, $fuente);
        }
    }

    protected function usuarioPlataforma(Rol $rol = Rol::Superadmin): User
    {
        $u = User::factory()->create();
        $u->forceFill(['organizacion_id' => null, 'rol' => $rol])->save();

        return $u->refresh();
    }
}
