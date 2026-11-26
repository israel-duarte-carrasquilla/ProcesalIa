<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Models\Instancia;
use App\Models\Revision;
use App\Models\Sujeto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** /plataforma/recolector: solo superadmin, sin ningún dato de casos ni de organizaciones. Datos sintéticos. */
class EstadoRecolectorTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    private const RADICADO = '05001310300120240000100';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-25 16:00:00', 'UTC')); // 11:00 en Bogotá
    }

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        return $u->refresh();
    }

    private function ver()
    {
        return $this->actingAs($this->superadmin())->get('/plataforma/recolector');
    }

    /** @return array<string, array{Rol}> */
    public static function rolesNoSuperadmin(): array
    {
        $roles = array_filter(Rol::cases(), fn (Rol $r) => $r !== Rol::Superadmin);

        return array_combine(array_map(fn (Rol $r) => $r->value, $roles), array_map(fn (Rol $r) => [$r], $roles));
    }

    #[DataProvider('rolesNoSuperadmin')]
    public function test_otros_roles_reciben_403(Rol $rol): void
    {
        $u = $rol->esDePlataforma() ? User::factory()->create() : $this->usuarioDe($this->organizacionActiva(), $rol);
        if ($rol->esDePlataforma()) {
            $u->forceFill(['rol' => $rol, 'organizacion_id' => null])->save();
        }

        $this->actingAs($u->refresh())->get('/plataforma/recolector')->assertForbidden();
    }

    public function test_invitado_va_al_login(): void
    {
        $this->get('/plataforma/recolector')->assertRedirect('/login');
    }

    public function test_estado_por_fuente(): void
    {
        $abierto = IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => '2026-11-25 15:42:00']);
        EstadoFuente::create([
            'fuente' => 'cpnu', 'fallos_consecutivos' => 0, 'exitos_consecutivos' => 7,
            'ultimo_ok_at' => '2026-11-25 15:59:00', 'ultimo_fallo_at' => '2026-11-25 12:00:00',
        ]);
        EstadoFuente::create([
            'fuente' => 'portal', 'fallos_consecutivos' => 9, 'exitos_consecutivos' => 0,
            'ultimo_ok_at' => '2026-11-25 15:41:00', 'ultimo_fallo_at' => '2026-11-25 15:58:00',
            'incidente_abierto_id' => $abierto->id, 'errores_internos_consecutivos' => 2,
        ]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Consulta de Procesos', 'Disponible', '25/11/2026 10:59', 'Fallos seguidos', '0', 'Éxitos seguidos', '7'])
            ->assertSeeInOrder(['Publicaciones Procesales', 'Caída desde 25/11/2026 10:42', '25/11/2026 10:58', 'Fallos seguidos', '9', 'Éxitos seguidos', '0', 'Errores internos seguidos', '2']);
    }

    public function test_fuente_sin_verificaciones(): void
    {
        $this->ver()->assertOk()->assertSee('Sin verificaciones aún');
    }

    public function test_historial_de_incidentes(): void
    {
        IncidenteFuente::create([
            'fuente' => 'cpnu', 'inicio_at' => '2026-11-20 13:00:00', 'fin_at' => '2026-11-20 14:12:00',
            'duracion_segundos' => 4320, 'usuarios_avisados' => 12, 'aviso_caida_at' => '2026-11-20 13:05:00',
            'usuarios_avisados_restablecimiento' => 11, 'aviso_restablecimiento_at' => '2026-11-20 14:13:00',
            'ultimo_http_status' => 429,
        ]);
        IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => '2026-11-25 15:42:00', 'ultimo_http_status' => 503]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Publicaciones Procesales', '25/11/2026 10:42', 'en curso', '503'])
            ->assertSeeInOrder(['Consulta de Procesos', '20/11/2026 08:00', '20/11/2026 09:12', '1 h 12 min', '12', '11', '429 (posible bloqueo)']);
    }

    public function test_historial_pagina_de_a_25(): void
    {
        for ($n = 0; $n < 30; $n++) {
            IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subDays($n + 1), 'fin_at' => now()->subDays($n + 1)->addMinutes(10), 'duracion_segundos' => 600]);
        }

        $p1 = $this->ver()->assertOk();
        $this->assertSame(25, substr_count($p1->getContent(), 'data-incidente='));
        $p2 = $this->actingAs($this->superadmin())->get('/plataforma/recolector?page=2')->assertOk();
        $this->assertSame(5, substr_count($p2->getContent(), 'data-incidente='));
    }

    public function test_revisiones_ultimas_24h_agregadas(): void
    {
        $caso = \App\Models\Caso::create(['radicado_base' => substr(self::RADICADO, 0, 21)]);
        $rev = fn (string $f, string $r, ?string $t, string $cuando) => Revision::create([
            'fuente' => $f, 'caso_id' => $caso->id, 'inicio' => $cuando, 'resultado' => $r, 'error_tipo' => $t,
        ]);
        foreach (range(1, 3) as $_) {
            $rev('cpnu', 'ok', null, '2026-11-25 10:00:00');
        }
        $rev('portal', 'error', 'timeout', '2026-11-25 09:00:00');
        $rev('portal', 'error', 'timeout', '2026-11-24 17:00:00');
        $rev('portal', 'error', 'timeout', '2026-11-24 15:59:00'); // más de 24 h: fuera

        $this->ver()->assertOk()
            ->assertViewHas('revisiones', function ($filas) {
                $mapa = collect($filas)->mapWithKeys(fn ($f) => ["{$f->fuente}|{$f->resultado}|{$f->error_tipo}" => (int) $f->total]);

                return $mapa->all() === ['cpnu|ok|' => 3, 'portal|error|timeout' => 2];
            })
            ->assertSeeInOrder(['Consulta de Procesos', 'Correcta', '3'])
            ->assertSeeInOrder(['Publicaciones Procesales', 'Error', 'timeout', '2']);
    }

    public function test_novedades_y_atraso_de_la_cola(): void
    {
        $fila = fn (array $extra) => DB::table('novedades_pendientes')->insert($extra + [
            'tipo' => 'x', 'payload' => '{}', 'created_at' => now(), 'intentos' => 0,
        ]);
        $fila([]);
        $fila(['intentos' => 3]);
        $fila(['intentos' => 10]);
        $fila(['despachada_at' => now()]);

        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        foreach (['recoleccion', 'recoleccion', 'recoleccion', 'default'] as $cola) {
            DB::table('jobs')->insert(['queue' => $cola, 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        }

        $this->ver()->assertOk()
            ->assertViewHas('novedades', ['pendientes' => 2, 'agotadas' => 1])
            ->assertViewHas('lotesPendientes', 3)
            ->assertSeeInOrder(['Novedades pendientes', '2', 'Agotadas', '1'])
            ->assertSeeInOrder(['Lotes de recolección en cola', '3']);
    }

    public function test_sin_datos_de_casos_ni_organizaciones(): void
    {
        $org = $this->organizacionActiva('Organizacion Secreta De Prueba');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);
        $seg = $this->seguir($org, $admin, self::RADICADO);
        $inst = Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => self::RADICADO, 'cod_despacho' => '050013103001', 'despacho_nombre' => 'JUZGADO FICTICIO']);
        Sujeto::create(['instancia_id' => $inst->id, 'cpnu_id_reg_sujeto' => 1, 'nombre' => 'PARTE FICTICIA SECRETA', 'nombre_normalizado' => 'PARTE FICTICIA SECRETA']);
        Revision::create([
            'fuente' => 'cpnu', 'caso_id' => $seg->caso_id, 'inicio' => now()->subHour(), 'resultado' => 'error',
            'error_tipo' => 'http', 'error_mensaje' => 'Fallo consultando '.self::RADICADO,
        ]);
        EstadoFuente::create(['fuente' => 'cpnu', 'fallos_consecutivos' => 1, 'ultimo_fallo_at' => now(), 'ultimo_error' => 'GET ...?numero='.self::RADICADO]);
        IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()->subMinutes(10), 'ultimo_error' => 'error con '.self::RADICADO]);

        $this->ver()->assertOk()
            ->assertSee('Consulta de Procesos')
            ->assertDontSee(self::RADICADO)
            ->assertDontSee(substr(self::RADICADO, 0, 21))
            ->assertDontSee('Organizacion Secreta De Prueba')
            ->assertDontSee('PARTE FICTICIA SECRETA')
            // El nombre del juzgado es público: sale solo en el directorio (sin prefijo), nunca con radicados ni conteos por juzgado.
            ->assertSeeInOrder(['Juzgados por atender', 'JUZGADO FICTICIO', 'Sin prefijo'])
            ->assertDontSee($admin->email)
            ->assertViewMissing('casos');
    }

    public function test_enlace_en_la_navegacion_solo_para_superadmin(): void
    {
        $enlace = 'href="'.route('plataforma.recolector').'"';
        $this->actingAs($this->superadmin())->get('/plataforma/organizaciones')->assertOk()->assertSee($enlace, false);

        $org = $this->organizacionActiva();
        $this->actingAs($this->usuarioDe($org, Rol::AdminOrganizacion))->get('/dashboard')->assertOk()->assertDontSee($enlace, false);
    }
}
