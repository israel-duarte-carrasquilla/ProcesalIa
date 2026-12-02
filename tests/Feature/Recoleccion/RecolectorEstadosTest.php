<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Fuentes\Cpnu\RitmoCpnu;
use App\Models\Caso;
use App\Models\DespachoPortal;
use App\Models\EstadoFila;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\Publicacion;
use App\Models\Revision;
use App\Models\User;
use App\Recoleccion\CanalCpnu;
use App\Recoleccion\ResumenCorrida;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/**
 * /plataforma/recolector, tarjetas del Plan 2c: corridas de estados, colas, por revisar,
 * capacidad y directorio de juzgados. Solo conteos (y nombres de juzgados, que son públicos):
 * nunca radicados. Datos sintéticos.
 */
class RecolectorEstadosTest extends TestCase
{
    use CreaEscenarios, RefreshDatabase;

    private Organizacion $org;

    private User $admin;

    private int $entrada = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-26 16:00:00', 'UTC')); // jueves, 11:00 en Bogotá
        config(['queue.default' => 'database']);
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
    }

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        return $u->refresh();
    }

    private function ver(string $query = '')
    {
        return $this->actingAs($this->superadmin())->get('/plataforma/recolector'.$query);
    }

    /** Radicado sintético de 23 dígitos (juzgado $j, número $n). */
    private static function radicado(int $j, int $n): string
    {
        return '0500140030'.sprintf('%02d', $j).'2026'.sprintf('%05d', $n).'00';
    }

    private static function juzgado(int $j): string
    {
        return sprintf('JUZGADO %03d CIVIL MUNICIPAL DE PRUEBA', $j);
    }

    private function seguida(int $j, int $n): Instancia
    {
        $rad = self::radicado($j, $n);
        $seg = $this->seguir($this->org, $this->admin, $rad);

        return Instancia::create(['caso_id' => $seg->caso_id, 'radicado' => $rad, 'cod_despacho' => substr($rad, 0, 12), 'despacho_nombre' => self::juzgado($j)]);
    }

    private function corrida(string $inicio, array $propios, array $deTrabajos = []): ResumenCorrida
    {
        $this->travelTo(Carbon::parse($inicio, 'UTC'));
        $r = new ResumenCorrida((string) Str::uuid(), '2026-11-26');
        foreach ($propios as $campo => $n) {
            $r->{$campo} = $n;
        }
        $r->registrar();
        foreach ($deTrabajos as $campo => $n) {
            ResumenCorrida::sumar($r->corridaId, $campo, $n);
        }
        $this->travelTo(Carbon::parse('2026-11-26 16:00:00', 'UTC'));

        return $r;
    }

    private function trabajo(string $cola, int $disponible, ?int $reservado = null): void
    {
        DB::table('jobs')->insert(['queue' => $cola, 'attempts' => 0, 'available_at' => $disponible, 'reserved_at' => $reservado,
            'created_at' => $disponible, 'payload' => json_encode(['displayName' => 'X', 'data' => ['command' => 'caso '.self::radicado(1, 1)]])]);
    }

    private function fallido(string $cola, string $cuando): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => $cola,
            'payload' => json_encode(['radicado' => self::radicado(1, 1)]),
            'exception' => 'RuntimeException: '.self::radicado(1, 1), 'failed_at' => $cuando,
        ]);
    }

    private function publicacion(): Publicacion
    {
        return Publicacion::create(['portal_file_entry_id' => ++$this->entrada, 'titulo' => 'estado '.$this->entrada, 'tipo' => 'estado', 'fecha_fijacion' => '2026-11-26']);
    }

    private function porRevisarPublicacion(Instancia $i, string $creada): void
    {
        DB::table('caso_publicacion')->insert(['publicacion_id' => $this->publicacion()->id, 'caso_id' => $i->caso_id, 'instancia_id' => null,
            'asignacion' => 'por_revisar', 'created_at' => $creada, 'updated_at' => $creada]);
    }

    private function filaEstado(Instancia $i, string $asignacion, string $creada): void
    {
        $fila = EstadoFila::create(['publicacion_id' => $this->publicacion()->id, 'caso_id' => $i->caso_id, 'instancia_id' => $i->id,
            'radicado' => $i->radicado, 'fecha_estado' => '2026-11-26', 'fecha_auto' => '2026-11-25', 'anotacion' => 'Auto fija fecha',
            'anotacion_hash' => EstadoFila::hash('Auto fija fecha'), 'asignacion' => $asignacion]);
        DB::table('estado_filas')->where('id', $fila->id)->update(['created_at' => $creada]);
    }

    // ------------------------------------------------------------------ corridas

    public function test_ultima_corrida_y_corridas_de_hoy_con_los_conteos_de_sus_trabajos(): void
    {
        $this->corrida('2026-11-26 12:00:00', ['juzgados' => 30, 'sinFormato' => 1, 'sinPrefijo' => 2, 'porRadicado' => 9],
            ['estadosEncontrados' => 25, 'estadosLeidos' => 24, 'estadosIncompletos' => 1, 'filasSeguidas' => 40, 'casosPrioritaria' => 35, 'fallidos' => 1, 'prefijoSinResultados' => 3]);
        $this->corrida('2026-11-26 13:01:00', ['juzgados' => 31, 'sinPrefijo' => 2, 'porRadicado' => 4],
            ['estadosEncontrados' => 6, 'estadosLeidos' => 5, 'filasSeguidas' => 7, 'casosPrioritaria' => 6]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Última corrida de estados', '26/11/2026 08:01',
                'Juzgados consultados', '31', 'Estados encontrados', '6', 'leídos', '5', 'incompletos', '0',
                'Filas de radicados seguidos', '7', 'Casos a la cola prioritaria', '6',
                'Juzgados sin formato', '0', 'Juzgados sin prefijo', '2', 'Juzgados con prefijo vencido', '0',
                'Casos por radicado', '4', 'Juzgados con falla', '0'])
            ->assertSeeInOrder(['Corridas de hoy', 'Hora', 'Juzgados', 'Encontrados', 'Leídos', 'Incompletos', 'Filas', 'Prioritaria',
                'Sin formato', 'Sin prefijo', 'Prefijo vencido', 'Por radicado', 'Fallas',
                '07:00', '30', '25', '24', '1', '40', '35', '1', '2', '3', '9', '1',
                '08:01', '31', '6', '5', '0', '7', '6', '0', '2', '0', '4', '0']);
    }

    public function test_sin_corridas_registradas(): void
    {
        $this->ver()->assertOk()->assertSee('Sin corridas de estados registradas')->assertSee('Ninguna corrida hoy');
    }

    public function test_las_corridas_de_ayer_no_salen_en_las_de_hoy(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 12:00:00', 'UTC'));
        (new ResumenCorrida('ayer', '2026-11-25'))->registrar();
        $this->travelTo(Carbon::parse('2026-11-26 16:00:00', 'UTC'));

        $this->ver()->assertOk()->assertSeeInOrder(['Última corrida de estados', '25/11/2026 07:00'])->assertSee('Ninguna corrida hoy');
    }

    // ------------------------------------------------------------------ colas

    public function test_colas_pendientes_espera_mas_antigua_y_fallidos_de_24_h(): void
    {
        $ahora = now()->getTimestamp();
        $this->trabajo('recoleccion', $ahora - 1500);           // espera 25 min
        $this->trabajo('recoleccion', $ahora - 60);
        $this->trabajo('recoleccion', $ahora + 600);            // aún no disponible: pendiente, no espera
        $this->trabajo('recoleccion', $ahora - 4000, $ahora - 30); // en curso
        $this->trabajo('prioritaria', $ahora - 7200);           // espera 2 h
        $this->trabajo('estados', $ahora - 30);
        $this->trabajo('portal', $ahora - 120);                 // Task 11: cola portal
        $this->fallido('estados', '2026-11-26 10:00:00');
        $this->fallido('estados', '2026-11-26 15:00:00');
        $this->fallido('prioritaria', '2026-11-25 15:59:00');   // hace más de 24 h

        $this->ver()->assertOk()
            ->assertViewHas('colas', fn ($c) => $c['filas'][1]['cola'] === 'recoleccion' && $c['filas'][1]['pendientes'] === 4 && $c['filas'][1]['en_curso'] === 1)
            ->assertSeeInOrder(['Colas', 'Cola', 'Pendientes', 'En curso', 'Espera más antigua', 'Fallidos (24 h)',
                'default', '0', '0', '—', '0',
                'recoleccion', '4', '1', '25 min', '0',
                'estados', '1', '0', 'menos de 1 min', '2',
                'prioritaria', '1', '0', '2 h', '0',
                'portal', '1', '0', '2 min', '0'])
            ->assertSee('Canal de CPNU: libre');
    }

    public function test_canal_de_cpnu_ocupado_y_desde_cuando(): void
    {
        $this->travelTo(Carbon::parse('2026-11-26 15:57:00', 'UTC'));
        CanalCpnu::tomar(330);
        $this->travelTo(Carbon::parse('2026-11-26 16:00:00', 'UTC'));

        $this->ver()->assertOk()->assertSee('Canal de CPNU: ocupado desde 26/11/2026 10:57 (3 min)');
    }

    // ------------------------------------------------------------------ por revisar

    public function test_por_revisar_reciente_cuenta_sin_alerta(): void
    {
        $i = $this->seguida(1, 1);
        $this->porRevisarPublicacion($i, '2026-11-26 14:00:00');
        $this->filaEstado($i, EstadoFila::POR_REVISAR, '2026-11-26 13:00:00');
        $this->filaEstado($i, EstadoFila::POR_REVISAR, '2026-11-26 15:00:00');
        $this->filaEstado($i, EstadoFila::AUTOMATICA, '2026-11-20 15:00:00');

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Por revisar', 'Publicaciones de casos', '1', 'la más antigua: hace 2 h',
                'Filas de estados', '2', 'la más antigua: hace 3 h'])
            ->assertDontSee('sin resolver hace más de 24 h');
    }

    public function test_por_revisar_de_mas_de_24_h_en_ambar(): void
    {
        $i = $this->seguida(1, 1);
        $this->porRevisarPublicacion($i, '2026-11-25 10:00:00');
        $this->filaEstado($i, EstadoFila::POR_REVISAR, '2026-11-24 16:00:00');
        $this->filaEstado($i, EstadoFila::POR_REVISAR, '2026-11-26 15:00:00');

        $this->ver()->assertOk()
            ->assertSee('data-por-revisar="ambar"', false)
            ->assertSee('Hay 2 filas sin resolver hace más de 24 h; revisa')
            ->assertSeeInOrder(['Filas de estados', '2', 'la más antigua: hace 2 d']);
    }

    public function test_nada_por_revisar(): void
    {
        $this->ver()->assertOk()->assertSee('data-por-revisar="ok"', false)->assertSee('Nada por revisar');
    }

    // ------------------------------------------------------------------ capacidad

    public function test_capacidad_con_deficit_y_objetivo(): void
    {
        $this->seguida(1, 1);
        $this->seguida(1, 2);
        $this->seguida(2, 3);
        // 3240 s por caso → 1 caso por hora; 2 horas de confirmación al día → 2 por día. Meta: los 3. Faltan 1.
        config(['fuentes.confirmacion.segundos_por_caso' => 3240, 'fuentes.confirmacion.horas_habil' => 2]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Capacidad de confirmación', 'Casos activos', '3', 'Meta: todos los casos cada día',
                'Necesarios por día', '3', 'Capacidad estimada por día', '2', '3240 s por caso', 'Déficit por día', '1'])
            ->assertDontSee('CONFIRMACION_CADA_DIAS');
    }

    public function test_capacidad_muestra_la_pausa_actual_de_cpnu_la_capacidad_estimada_y_la_cobertura_de_24_h(): void
    {
        $this->seguida(1, 1);
        $this->seguida(2, 2);
        config(['fuentes.cpnu.pausa_ms' => 5000, 'fuentes.cpnu.pausa_min_ms' => 1500]);
        RitmoCpnu::registrarPeticion(1000);
        // 86400 × 0,9 / (5 + 1) = 12 960 casos por día.
        $caso = Caso::query()->orderBy('id')->firstOrFail();
        Revision::create(['fuente' => 'cpnu', 'caso_id' => $caso->id, 'inicio' => now()->subHour(), 'resultado' => 'sin_cambios', 'duracion_ms' => 6000, 'modo' => 'ligera']);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Pausa actual de CPNU', '5000 ms', 'latencia media', '1000 ms',
                'Capacidad estimada de la revisión ligera', '12960',
                'Casos revisados en las últimas 24 h', '1 de 2', '50', 'Déficit', '1']);
    }

    // ------------------------------------------------------------------ directorio

    public function test_directorio_conteos_por_estado_y_tabla_de_los_que_no_estan_bien(): void
    {
        $this->seguida(1, 1);
        $this->seguida(2, 2);
        $this->seguida(3, 3);
        $this->seguida(4, 4);
        $this->seguida(5, 5);
        DespachoPortal::create(['despacho_nombre' => self::juzgado(1), 'prefijo_portal' => 'p1', 'ultimo_estado_fecha' => '2026-11-25']);
        DespachoPortal::create(['despacho_nombre' => self::juzgado(2), 'prefijo_portal' => 'p2', 'prefijos_alternos' => ['p2b'], 'ultimo_estado_fecha' => '2026-11-26']);
        DespachoPortal::create(['despacho_nombre' => self::juzgado(3), 'prefijo_portal' => 'p3', 'ultimo_estado_fecha' => '2026-11-26',
            'sin_formato' => true, 'sin_formato_desde' => '2026-11-25 12:00:00', 'ultimo_intento_at' => '2026-11-26 15:00:00']);
        DespachoPortal::create(['despacho_nombre' => self::juzgado(4), 'prefijo_portal' => 'p4', 'ultimo_estado_fecha' => '2026-11-18', 'ultimo_intento_at' => '2026-11-26 14:05:00']);
        // Juzgado 5 sin fila en el directorio: sin prefijo. Juzgado 9 sin casos seguidos: no cuenta.
        DespachoPortal::create(['despacho_nombre' => self::juzgado(9), 'prefijo_portal' => null]);

        $this->ver()->assertOk()
            ->assertSeeInOrder(['Directorio de juzgados', 'Con prefijo al día', '2', 'Con prefijos alternos', '1',
                'Sin prefijo', '1', 'Sin formato', '1', 'Prefijo vencido', '1', 'Total', '5'])
            ->assertSeeInOrder(['Juzgados por atender', 'Juzgado', 'Estado', 'Último estado', 'Último intento',
                self::juzgado(5), 'Sin prefijo', '—', '—',
                self::juzgado(3), 'Sin formato', '26/11/2026', '26/11/2026 10:00',
                self::juzgado(4), 'Prefijo vencido', '18/11/2026', '26/11/2026 09:05'])
            ->assertDontSee(self::juzgado(1))
            ->assertDontSee(self::juzgado(2))
            ->assertDontSee(self::juzgado(9))
            ->assertDontSee('p2b');
    }

    public function test_directorio_paginado(): void
    {
        foreach (range(1, 27) as $j) {
            $this->seguida($j, $j);
        }

        $this->ver()->assertOk()->assertSee(self::juzgado(25))->assertDontSee(self::juzgado(26))->assertSee('juzgados=2', false);
        $this->ver('?juzgados=2')->assertOk()->assertSee(self::juzgado(27))->assertDontSee(self::juzgado(1).'<');
    }

    // ------------------------------------------------------------------ privacidad, acceso y consultas

    public function test_ningun_radicado_en_la_pagina(): void
    {
        $radicados = [];
        foreach ([1, 2, 3] as $j) {
            $i = $this->seguida($j, 100 + $j);
            $radicados[] = $i->radicado;
            $this->porRevisarPublicacion($i, '2026-11-24 10:00:00');
            $this->filaEstado($i, EstadoFila::POR_REVISAR, '2026-11-24 10:00:00');
        }
        DespachoPortal::create(['despacho_nombre' => self::juzgado(2), 'prefijo_portal' => 'p2', 'ultimo_estado_fecha' => '2026-11-10']);
        $this->trabajo('prioritaria', now()->getTimestamp() - 100);
        $this->fallido('estados', '2026-11-26 15:00:00');
        $this->corrida('2026-11-26 13:00:00', ['juzgados' => 3], ['filasSeguidas' => 3]);
        CanalCpnu::tomar(330);

        $html = $this->ver()->assertOk()->assertSee('Juzgados por atender')->getContent();

        foreach ($radicados as $rad) {
            $this->assertStringNotContainsString($rad, $html);
            $this->assertStringNotContainsString(substr($rad, 0, 21), $html);
        }
        $this->assertStringNotContainsString(self::radicado(1, 1), $html);
        $this->assertDoesNotMatchRegularExpression('/\d{21,}/', $html);
        $this->assertStringNotContainsString('RuntimeException', $html);
    }

    public function test_otros_roles_reciben_403(): void
    {
        $this->seguida(1, 1);
        $this->actingAs($this->admin)->get('/plataforma/recolector')->assertForbidden();
        $fin = User::factory()->create();
        $fin->forceFill(['rol' => Rol::FinanzasPlataforma, 'organizacion_id' => null])->save();
        $this->actingAs($fin->refresh())->get('/plataforma/recolector')->assertForbidden();
    }

    /** Agrega un escenario de $n juzgados (desde $desde) y cuenta las consultas de la página. */
    private function consultasCon(int $n, int $desde, User $u): int
    {
        foreach (range($desde, $desde + $n - 1) as $j) {
            $i = $this->seguida($j, $j);
            DespachoPortal::create(['despacho_nombre' => self::juzgado($j), 'prefijo_portal' => "p{$j}", 'ultimo_estado_fecha' => $j % 2 ? '2026-11-10' : '2026-11-26']);
            $this->porRevisarPublicacion($i, '2026-11-24 10:00:00');
            $this->filaEstado($i, EstadoFila::POR_REVISAR, '2026-11-24 10:00:00');
            $this->trabajo('recoleccion', now()->getTimestamp() - $j);
            $this->fallido('estados', '2026-11-26 15:00:00');
            $this->corrida('2026-11-26 1'.($j % 6).':00:00', ['juzgados' => $j], ['estadosLeidos' => 1]);
        }
        $this->seguida(90 + $desde, 90 + $desde); // uno sin prefijo, para la tabla

        $this->actingAs($u)->get('/plataforma/recolector')->assertOk(); // calienta cachés ajenas (p. ej. incidentes abiertos)
        $consultas = 0;
        DB::listen(function () use (&$consultas) {
            $consultas++;
        });
        $this->actingAs($u)->get('/plataforma/recolector')->assertOk();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $consultas;
    }

    public function test_las_consultas_no_crecen_con_los_datos(): void
    {
        config(['cache.default' => 'database']); // como en producción: la caché también consulta la base
        $u = $this->superadmin();

        $pocas = $this->consultasCon(2, 1, $u);
        $muchas = $this->consultasCon(12, 3, $u);

        $this->assertSame($pocas, $muchas);
        // Task 11: +5 (ritmo de CPNU en la caché y cobertura de 24 h), constantes.
        $this->assertLessThanOrEqual(42, $muchas);
    }
}
