<?php

namespace Tests\Feature;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrganizacionTest extends TestCase
{
    use RefreshDatabase;

    private function organizacion(): Organizacion
    {
        return Organizacion::create([
            'nombre' => 'Bufete Uno',
            'origen' => 'registro',
            'terminos_version_aceptada' => '1.0',
            'terminos_aceptados_at' => now(),
        ])->refresh();
    }

    public function test_aprobar_cambia_estado_y_audita(): void
    {
        $super = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);
        $org = $this->organizacion();
        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->estado);

        $org->aprobar($super);

        $org->refresh();
        $this->assertSame(EstadoOrganizacion::Activa, $org->estado);
        $this->assertTrue($org->estaActiva());
        $this->assertSame($super->id, $org->aprobada_por);
        $this->assertNotNull($org->aprobada_at);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'organizacion.aprobada',
            'entidad_tipo' => Organizacion::class,
            'entidad_id' => $org->id,
            'organizacion_id' => $org->id,
            'user_id' => $super->id,
        ]);
        $fila = DB::table('auditoria')->where('accion', 'organizacion.aprobada')->first();
        $antes = json_decode($fila->antes, true);
        $despues = json_decode($fila->despues, true);
        $this->assertSame('pendiente_aprobacion', $antes['estado']);
        $this->assertNull($antes['aprobada_por']);
        $this->assertNull($antes['aprobada_at']);
        $this->assertSame('activa', $despues['estado']);
        $this->assertSame($super->id, $despues['aprobada_por']);
        $this->assertNotNull($despues['aprobada_at']);
    }

    public function test_rechazar_y_suspender_auditan(): void
    {
        $super = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);
        $org = $this->organizacion();

        $org->rechazar($super);
        $this->assertSame(EstadoOrganizacion::Rechazada, $org->refresh()->estado);
        $otra = $this->organizacion();
        $otra->aprobar($super);
        $otra->suspender($super);
        $org = $otra;
        $this->assertSame(EstadoOrganizacion::Suspendida, $org->refresh()->estado);

        $this->assertSame(1, DB::table('auditoria')->where('accion', 'organizacion.rechazada')->count());
        $this->assertSame(1, DB::table('auditoria')->where('accion', 'organizacion.suspendida')->count());
    }

    public function test_solo_superadmin_puede_aprobar(): void
    {
        $org = $this->organizacion();
        $admin = User::factory()->create(['rol' => Rol::AdminOrganizacion, 'organizacion_id' => $org->id]);

        foreach (['aprobar', 'rechazar', 'suspender'] as $metodo) {
            try {
                $org->$metodo($admin);
                $this->fail("$metodo debió lanzar AuthorizationException");
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->refresh()->estado);
        $this->assertSame(0, DB::table('auditoria')->count());
    }

    public function test_rol_y_organizacion_no_son_asignables_en_masa(): void
    {
        $user = User::create([
            'name' => 'X', 'email' => 'x@example.com', 'password' => 'secret123',
            'rol' => 'superadmin', 'organizacion_id' => 1,
        ]);

        $user->refresh();
        $this->assertNull($user->rol);
        $this->assertNull($user->organizacion_id);

        $user->fill(['rol' => 'superadmin', 'organizacion_id' => 1]);
        $this->assertNull($user->rol);
        $this->assertNull($user->organizacion_id);
    }

    public static function transicionesInvalidas(): array
    {
        return [
            'aprobar rechazada' => ['rechazada', 'aprobar'],
            'aprobar activa' => ['activa', 'aprobar'],
            'rechazar activa' => ['activa', 'rechazar'],
            'suspender pendiente' => ['pendiente_aprobacion', 'suspender'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transicionesInvalidas')]
    public function test_transiciones_no_permitidas_lanzan_excepcion(string $estado, string $metodo): void
    {
        $super = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);
        $org = $this->organizacion();
        $org->forceFill(['estado' => $estado])->save();

        try {
            $org->$metodo($super);
            $this->fail('Debió lanzar LogicException');
        } catch (\LogicException $e) {
            $this->assertStringContainsString($estado, $e->getMessage());
        }
        $this->assertSame($estado, $org->refresh()->estado->value);
        $this->assertSame(0, DB::table('auditoria')->count());
    }

    public function test_reactivar_desde_suspendida(): void
    {
        $super = User::factory()->create(['rol' => Rol::Superadmin, 'organizacion_id' => null]);
        $org = $this->organizacion();
        $org->aprobar($super);
        $org->suspender($super);
        $org->aprobar($super);

        $this->assertSame(EstadoOrganizacion::Activa, $org->refresh()->estado);
        $this->assertSame(2, DB::table('auditoria')->where('accion', 'organizacion.aprobada')->count());
    }

    public function test_estado_no_es_asignable_en_masa(): void
    {
        $org = Organizacion::create(['nombre' => 'X', 'origen' => 'registro', 'estado' => 'activa', 'aprobada_por' => 1])->refresh();

        $this->assertSame(EstadoOrganizacion::PendienteAprobacion, $org->estado);
        $this->assertNull($org->aprobada_por);
    }
}
