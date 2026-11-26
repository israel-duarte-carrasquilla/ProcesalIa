<?php

namespace Tests\Feature\Organizaciones;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionFacturacionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * La prueba ejecuta DDL (down/up). En SQLite es transaccional; en MySQL/MariaDB hace commit
     * implícito, así que allí no se abre transacción. En ambos casos cada prueba deja el esquema
     * migrado y borra sus filas en tearDown.
     */
    protected function connectionsToTransact(): array
    {
        $conexion = config('database.default');

        return config("database.connections.{$conexion}.driver") === 'sqlite' ? [$conexion] : [];
    }

    /** @var list<int> */
    private array $ids = [];

    protected function tearDown(): void
    {
        if (! Schema::hasColumn('organizaciones', 'numero_identificacion')) {
            $this->migracion()->up();
        }
        DB::table('organizaciones')->whereIn('id', $this->ids)->delete();

        parent::tearDown();
    }

    private const ARCHIVO = '2026_11_30_000001_datos_facturacion_en_organizaciones.php';

    private function migracion(): Migration
    {
        return require database_path('migrations/'.self::ARCHIVO);
    }

    public function test_backfill_desde_la_forma_anterior(): void
    {
        $m = $this->migracion();
        $m->down();
        $this->assertTrue(Schema::hasColumn('organizaciones', 'nit'));
        $this->assertFalse(Schema::hasColumn('organizaciones', 'numero_identificacion'));

        $base = ['estado' => 'activa', 'origen' => 'superadmin', 'created_at' => now(), 'updated_at' => now()];
        $this->ids[] = $conNit = DB::table('organizaciones')->insertGetId(['nombre' => 'Bufete Sintético SAS', 'nit' => '900123456'] + $base);
        $this->ids[] = $sinNit = DB::table('organizaciones')->insertGetId(['nombre' => 'Otra Org', 'nit' => null] + $base);
        $this->ids[] = $nitVacio = DB::table('organizaciones')->insertGetId(['nombre' => 'Org Vacía', 'nit' => ''] + $base);

        $m->up();

        $this->assertFalse(Schema::hasColumn('organizaciones', 'nit'));
        $a = DB::table('organizaciones')->find($conNit);
        $this->assertSame('NIT', $a->tipo_identificacion);
        $this->assertSame('900123456', $a->numero_identificacion);
        $this->assertSame('Bufete Sintético SAS', $a->facturacion_nombre);

        $b = DB::table('organizaciones')->find($sinNit);
        $this->assertNull($b->tipo_identificacion);
        $this->assertNull($b->numero_identificacion);
        $this->assertSame('Otra Org', $b->facturacion_nombre);

        $c = DB::table('organizaciones')->find($nitVacio);
        $this->assertNull($c->tipo_identificacion);
        $this->assertNull($c->numero_identificacion);

        foreach (['facturacion_direccion', 'facturacion_ciudad', 'facturacion_telefono', 'contacto_facturacion_nombre',
            'contacto_facturacion_telefono', 'contacto_facturacion_correo'] as $col) {
            $this->assertTrue(Schema::hasColumn('organizaciones', $col), $col);
            $this->assertNull($a->{$col});
        }
    }

    public function test_down_restaura_nit(): void
    {
        $this->ids[] = $id = DB::table('organizaciones')->insertGetId([
            'nombre' => 'Org', 'estado' => 'activa', 'origen' => 'superadmin',
            'tipo_identificacion' => 'NIT', 'numero_identificacion' => '900123456-8', 'facturacion_nombre' => 'Org',
        ]);

        $this->migracion()->down();

        $this->assertSame('900123456-8', DB::table('organizaciones')->find($id)->nit);
        foreach (['numero_identificacion', 'tipo_identificacion', 'facturacion_nombre', 'contacto_facturacion_correo'] as $col) {
            $this->assertFalse(Schema::hasColumn('organizaciones', $col), $col);
        }
    }

    public function test_up_se_niega_si_un_nit_no_cabe(): void
    {
        $m = $this->migracion();
        $m->down();
        $this->ids[] = $id = DB::table('organizaciones')->insertGetId([
            'nombre' => 'Org', 'estado' => 'activa', 'origen' => 'superadmin', 'nit' => str_repeat('9', 31),
        ]);

        try {
            $m->up();
            $this->fail('Debía negarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString((string) $id, $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('organizaciones', 'nit'));
        DB::table('organizaciones')->where('id', $id)->update(['nit' => null]);
    }
}
