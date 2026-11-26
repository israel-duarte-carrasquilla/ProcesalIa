<?php

namespace Tests\Feature\Recoleccion;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Datos sintéticos: ningún radicado es real. */
class MigracionFechasRevisionTest extends TestCase
{
    use RefreshDatabase;

    private const ARCHIVO = '2026_12_01_000001_fechas_revision_y_novedad.php';

    private const CASOS = ['ultima_revision_at', 'ultima_revision_cpnu_at', 'ultima_revision_portal_at', 'ultima_novedad_at'];

    protected function setUp(): void
    {
        parent::setUp();

        // down()/up() son DDL: en MySQL/MariaDB hacen commit implícito y romperían RefreshDatabase.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('La prueba de la migración solo corre en SQLite (DDL transaccional).');
        }
    }

    private function migracion(): Migration
    {
        return require database_path('migrations/'.self::ARCHIVO);
    }

    private function caso(string $base): int
    {
        return DB::table('casos')->insertGetId(['radicado_base' => $base, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function revision(int $casoId, string $fuente, string $resultado, string $inicio): void
    {
        DB::table('revisiones')->insert([
            'caso_id' => $casoId, 'fuente' => $fuente, 'resultado' => $resultado, 'inicio' => $inicio,
            'created_at' => $inicio, 'updated_at' => $inicio,
        ]);
    }

    private function instancia(int $casoId, string $radicado, string $creada): int
    {
        return DB::table('instancias')->insertGetId([
            'caso_id' => $casoId, 'radicado' => $radicado, 'cod_despacho' => '050013103001',
            'created_at' => $creada, 'updated_at' => $creada,
        ]);
    }

    private function seguimiento(int $casoId): int
    {
        $org = DB::table('organizaciones')->insertGetId(['nombre' => 'Org '.$casoId, 'estado' => 'activa', 'origen' => 'superadmin']);

        return DB::table('seguimientos')->insertGetId([
            'organizacion_id' => $org, 'caso_id' => $casoId, 'activo_desde' => '2026-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_backfill_desde_revisiones_y_filas_nuevas(): void
    {
        $this->migracion()->down();
        foreach (self::CASOS as $col) {
            $this->assertFalse(Schema::hasColumn('casos', $col), $col);
        }
        $this->assertFalse(Schema::hasColumn('seguimientos', 'ultima_novedad_reportada_at'));

        // Caso A: revisiones de ambas fuentes, errores más recientes que no cuentan, y novedades.
        $a = $this->caso('050013103001202400001');
        $this->revision($a, 'cpnu', 'ok', '2026-05-10 13:00:00');
        $this->revision($a, 'cpnu', 'sin_cambios', '2026-05-12 13:00:00');
        $this->revision($a, 'cpnu', 'error', '2026-05-13 13:00:00');
        $this->revision($a, 'portal', 'sin_cambios', '2026-05-11 14:00:00');
        $this->revision($a, 'portal', 'error', '2026-05-14 14:00:00');
        $this->revision($a, 'fijacion', 'ok', '2026-05-15 14:00:00'); // no es una fuente
        $inst = $this->instancia($a, '05001310300120240000100', '2026-05-01 10:00:00');
        DB::table('actuaciones')->insert([
            'instancia_id' => $inst, 'cpnu_id_reg_actuacion' => 9001, 'nombre' => 'Auto Sintetico',
            'created_at' => '2026-05-09 08:00:00', 'updated_at' => '2026-05-09 08:00:00',
        ]);
        $pub = DB::table('publicaciones')->insertGetId([
            'portal_file_entry_id' => 7001, 'titulo' => 'Estado sintetico', 'tipo' => 'estado',
            'created_at' => '2026-05-01 00:00:00', 'updated_at' => '2026-05-01 00:00:00',
        ]);
        DB::table('caso_publicacion')->insert([
            'publicacion_id' => $pub, 'caso_id' => $a, 'asignacion' => 'por_revisar',
            'created_at' => '2026-05-11 09:30:00', 'updated_at' => '2026-05-11 09:30:00',
        ]);
        $segA = $this->seguimiento($a);

        // Caso B: solo errores y una instancia sin actuaciones.
        $b = $this->caso('050013103001202400002');
        $this->revision($b, 'cpnu', 'error', '2026-05-12 13:00:00');
        $this->instancia($b, '05001310300120240000200', '2026-05-03 10:00:00');

        // Caso C: nada.
        $c = $this->caso('050013103001202400003');

        $this->migracion()->up();

        $fila = fn (int $id) => DB::table('casos')->find($id);
        $this->assertSame('2026-05-12 13:00:00', $fila($a)->ultima_revision_cpnu_at);
        $this->assertSame('2026-05-11 14:00:00', $fila($a)->ultima_revision_portal_at);
        $this->assertSame('2026-05-12 13:00:00', $fila($a)->ultima_revision_at);
        $this->assertSame('2026-05-11 09:30:00', $fila($a)->ultima_novedad_at);

        $this->assertNull($fila($b)->ultima_revision_at);
        $this->assertNull($fila($b)->ultima_revision_cpnu_at);
        $this->assertNull($fila($b)->ultima_revision_portal_at);
        $this->assertSame('2026-05-03 10:00:00', $fila($b)->ultima_novedad_at);

        foreach (self::CASOS as $col) {
            $this->assertNull($fila($c)->{$col}, $col);
        }
        $this->assertNull(DB::table('seguimientos')->find($segA)->ultima_novedad_reportada_at);
    }

    public function test_up_es_idempotente_y_no_retrocede_valores_mas_nuevos(): void
    {
        $a = $this->caso('050013103001202400001');
        $this->revision($a, 'cpnu', 'ok', '2026-05-10 13:00:00');
        // Ya migrada: el reconciliador dejó un valor más nuevo que el de revisiones.
        DB::table('casos')->where('id', $a)->update([
            'ultima_revision_cpnu_at' => '2026-05-20 13:00:00',
            'ultima_revision_at' => '2026-05-20 13:00:00',
            'ultima_novedad_at' => '2026-05-20 13:00:00',
        ]);

        $this->migracion()->up();
        $this->migracion()->up();

        $f = DB::table('casos')->find($a);
        $this->assertSame('2026-05-20 13:00:00', $f->ultima_revision_cpnu_at);
        $this->assertSame('2026-05-20 13:00:00', $f->ultima_revision_at);
        $this->assertSame('2026-05-20 13:00:00', $f->ultima_novedad_at);
        $this->assertNull($f->ultima_revision_portal_at);
    }

    public function test_down_quita_las_columnas_y_se_puede_repetir(): void
    {
        $this->migracion()->down();
        $this->migracion()->down();

        foreach (self::CASOS as $col) {
            $this->assertFalse(Schema::hasColumn('casos', $col), $col);
        }
        $this->assertFalse(Schema::hasColumn('seguimientos', 'ultima_novedad_reportada_at'));
        $this->assertTrue(Schema::hasColumn('casos', 'solo_portal'));

        $this->migracion()->up();
        foreach (self::CASOS as $col) {
            $this->assertTrue(Schema::hasColumn('casos', $col), $col);
        }
        $this->assertTrue(Schema::hasColumn('seguimientos', 'ultima_novedad_reportada_at'));
    }
}
