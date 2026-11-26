<?php

namespace Tests\Feature\Organizaciones;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionFacturacionTest extends TestCase
{
    use RefreshDatabase;

    private const ARCHIVO = '2026_11_30_000001_datos_facturacion_en_organizaciones.php';

    protected function setUp(): void
    {
        parent::setUp();

        // Estas pruebas ejecutan down()/up() (DDL). En MySQL/MariaDB la DDL no es transaccional:
        // hace commit implícito, rompe la transacción de RefreshDatabase y alteraría el esquema
        // que comparte el resto de la suite en CI. En SQLite la DDL se revierte con la transacción.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('La prueba de la migración solo corre en SQLite (DDL transaccional).');
        }
    }

    private function migracion(): Migration
    {
        return require database_path('migrations/'.self::ARCHIVO);
    }

    /** Vuelve a la forma anterior (columna nit) e inserta filas; devuelve sus ids por nombre. */
    private function formaAnterior(array $nits): array
    {
        $this->migracion()->down();
        $this->assertTrue(Schema::hasColumn('organizaciones', 'nit'));

        $ids = [];
        foreach ($nits as $nombre => $nit) {
            $ids[$nombre] = DB::table('organizaciones')->insertGetId([
                'nombre' => $nombre, 'nit' => $nit, 'estado' => 'activa', 'origen' => 'superadmin',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    private function fila(int $id): object
    {
        return DB::table('organizaciones')->find($id);
    }

    public function test_backfill_desde_la_forma_anterior(): void
    {
        $ids = $this->formaAnterior([
            'Con DV' => '900123456-8',
            'Con puntos' => '800.197.268-4',
            'Sin guion' => ' 9001234568 ',
            'Sin guion 2' => '900123455',
            'DV incorrecto' => '900123456-7',
            'Con puntos 2' => '900.123.456-8',
            'Espacio duro' => "\u{00A0}800197268-4\u{00A0}",
            'Sin DV' => '900123456',
            'Inválido' => '900-ABC',
            'Sin nit' => null,
            'Vacío' => '   ',
        ]);

        $this->migracion()->up();

        $this->assertFalse(Schema::hasColumn('organizaciones', 'nit'));
        $esperado = [
            'Con DV' => ['NIT', '900123456-8'],
            'Con puntos' => ['NIT', '800197268-4'],
            'Sin guion' => [null, '9001234568'],   // sin guion no se adivina el DV
            'Sin guion 2' => [null, '900123455'],
            'DV incorrecto' => [null, '900123456-7'],
            'Con puntos 2' => ['NIT', '900123456-8'],
            'Espacio duro' => ['NIT', '800197268-4'],
            'Sin DV' => [null, '900123456'],   // no se adivina: queda para revisar
            'Inválido' => [null, '900-ABC'],
            'Sin nit' => [null, null],
            'Vacío' => [null, null],
        ];
        foreach ($esperado as $nombre => [$tipo, $numero]) {
            $f = $this->fila($ids[$nombre]);
            $this->assertSame($tipo, $f->tipo_identificacion, $nombre);
            $this->assertSame($numero, $f->numero_identificacion, $nombre);
            $this->assertSame($nombre, $f->facturacion_nombre, $nombre);
        }

        foreach (['facturacion_direccion', 'facturacion_ciudad', 'facturacion_telefono', 'contacto_facturacion_nombre',
            'contacto_facturacion_telefono', 'contacto_facturacion_correo'] as $col) {
            $this->assertTrue(Schema::hasColumn('organizaciones', $col), $col);
        }
    }

    public function test_up_se_niega_si_un_nit_no_cabe_sin_tocar_el_esquema(): void
    {
        $ids = $this->formaAnterior(['Larga' => str_repeat('9', 31), 'Cabe' => '  '.str_repeat('9', 30).'  ']);

        try {
            $this->migracion()->up();
            $this->fail('Debía negarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString((string) $ids['Larga'], $e->getMessage());
            $this->assertStringNotContainsString((string) $ids['Cabe'], $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('organizaciones', 'nit'));
        $this->assertFalse(Schema::hasColumn('organizaciones', 'tipo_identificacion'));
    }

    public function test_reanuda_tras_una_migracion_parcial(): void
    {
        $ids = $this->formaAnterior(['Org' => '900.123.456-8']);
        // Simula un fallo en MariaDB justo después del renombre (DDL ya confirmada, migración sin registrar).
        Schema::table('organizaciones', fn (Blueprint $t) => $t->renameColumn('nit', 'numero_identificacion'));
        Schema::table('organizaciones', fn (Blueprint $t) => $t->string('tipo_identificacion', 10)->nullable());

        $this->migracion()->up();

        $f = $this->fila($ids['Org']);
        $this->assertSame('NIT', $f->tipo_identificacion);
        $this->assertSame('900123456-8', $f->numero_identificacion);
        $this->assertSame('Org', $f->facturacion_nombre);
        $this->assertTrue(Schema::hasColumn('organizaciones', 'contacto_facturacion_correo'));
    }

    public function test_up_y_down_se_pueden_repetir(): void
    {
        $id = DB::table('organizaciones')->insertGetId([
            'nombre' => 'Org', 'estado' => 'activa', 'origen' => 'superadmin', 'facturacion_nombre' => 'Razón Social',
            'tipo_identificacion' => 'CC', 'numero_identificacion' => '1020304050',
        ]);

        $this->migracion()->up();
        $f = $this->fila($id);
        $this->assertSame('CC', $f->tipo_identificacion);
        $this->assertSame('1020304050', $f->numero_identificacion);
        $this->assertSame('Razón Social', $f->facturacion_nombre);

        $this->migracion()->down();
        $this->migracion()->down();
        $this->assertSame('1020304050', $this->fila($id)->nit);
        foreach (['numero_identificacion', 'tipo_identificacion', 'facturacion_nombre', 'contacto_facturacion_correo'] as $col) {
            $this->assertFalse(Schema::hasColumn('organizaciones', $col), $col);
        }
    }

    public function test_la_migracion_no_depende_del_dominio(): void
    {
        // La regla de NIT va congelada dentro de la migración: cambiar el dominio no debe alterarla.
        $fuente = file_get_contents(database_path('migrations/'.self::ARCHIVO));

        $this->assertStringNotContainsString('App\\Dominio', $fuente);
        $this->assertStringNotContainsString('App\\Enums', $fuente);
    }
}
