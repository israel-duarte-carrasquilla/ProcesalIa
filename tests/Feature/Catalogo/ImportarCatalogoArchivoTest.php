<?php

namespace Tests\Feature\Catalogo;

use App\Models\CatalogoDespacho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Archivo del dueño convertido a CSV. Filas SINTÉTICAS (jueces, teléfonos y correos inventados). */
class ImportarCatalogoArchivoTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADO = "TIPO,JURISDICCIÓN,DISTRITO,CIRCUITO,DEPARTAMENTO,MUNICIPIO,CODIGO DESPACHO,NOMBRE DESPACHO,JUEZ/MAGISTRADO DESPACHO,DIRECCIÓN DESPACHO,TELÉFONO,CORREO,ÁREA,TIPO DE ENTIDAD,ESPECIALIDAD\n";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 15:00:00');
        $this->dir = sys_get_temp_dir().'/catalogo-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function csv(string $contenido, string $nombre = 'catalogo.csv'): string
    {
        file_put_contents($ruta = $this->dir.'/'.$nombre, $contenido);

        return $ruta;
    }

    private function filas(): string
    {
        return self::ENCABEZADO
            ."JUZGADO,ORDINARIA,BARRANQUILLA,BARRANQUILLA,ATLÁNTICO,BARRANQUILLA,080013110009,JUZGADO 009 DE FAMILIA DE BARRANQUILLA,JUEZ FICTICIO UNO,CALLE FALSA 123,6050000001,j09fam@correo.invalid,FAMILIA,JUZGADO DE CIRCUITO,FAMILIA\n"
            // Excel quitó el cero inicial (código como número).
            ."JUZGADO,ORDINARIA,BARRANQUILLA,SOLEDAD,ATLÁNTICO,SOLEDAD,87584003004,JUZGADO 004 CIVIL MUNICIPAL DE SOLEDAD,JUEZ FICTICIO DOS,CARRERA FALSA 45,6050000002,j04civ@correo.invalid,CIVIL,JUZGADO MUNICIPAL,CIVIL\n"
            ."NOTARIA,NOTARIA,BARRANQUILLA,BARRANQUILLA,ATLÁNTICO,BARRANQUILLA,080019999001,NOTARÍA PRIMERA FICTICIA,NOTARIO FICTICIO,CALLE FALSA 1,6050000003,notaria@correo.invalid,,,\n"
            .",,,,,,,,,,,,,,\n"
            ."JUZGADO,ORDINARIA,VALLEDUPAR,VALLEDUPAR,CESAR,AGUSTÍN CODAZZI,2001340890XX,JUZGADO CON CÓDIGO MALO,JUEZ FICTICIO TRES,,,,,,\n";
    }

    public function test_completa_lo_existente_y_agrega_lo_que_falta_sin_datos_personales(): void
    {
        CatalogoDespacho::create([
            'codigo' => '080013110009', 'nombre' => 'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA', 'fuente' => 'portal',
            'entidad' => 'JUZGADO DE CIRCUITO', 'departamento' => 'ATLÁNTICO', 'activo' => true, ...CatalogoDespacho::columnasDeCodigo('080013110009'),
        ]);

        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $this->csv($this->filas())])
            ->expectsOutputToContain('Filas: 5; completados: 1; nuevos: 1; notarías omitidas: 1; código inválido: 1; vacías: 1.')
            ->assertSuccessful();

        $this->assertSame(2, CatalogoDespacho::count());
        $f = CatalogoDespacho::where('codigo', '080013110009')->sole();
        // Del archivo solo departamento, municipio, distrito y circuito; el nombre del portal se queda.
        $this->assertSame(['JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA', 'portal', 'ATLÁNTICO', 'BARRANQUILLA', 'BARRANQUILLA', 'BARRANQUILLA', 'JUZGADO DE CIRCUITO'],
            [$f->nombre, $f->fuente, $f->departamento, $f->municipio, $f->distrito, $f->circuito, $f->entidad]);

        $n = CatalogoDespacho::where('codigo', '087584003004')->sole();
        $this->assertSame(['JUZGADO 004 CIVIL MUNICIPAL DE SOLEDAD', 'archivo', 'SOLEDAD', 'SOLEDAD', '40', '03', '004'],
            [$n->nombre, $n->fuente, $n->municipio, $n->circuito, $n->entidad_codigo, $n->especialidad_codigo, $n->numero]);
        $this->assertNull($n->entidad);
        $this->assertNull($n->especialidad);

        // Nada de jueces, direcciones, teléfonos ni correos en ninguna columna.
        $todo = json_encode(CatalogoDespacho::all()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['FICTICIO', 'FALSA', '605000', '@correo.invalid', 'NOTAR'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $todo);
        }
    }

    public function test_punto_y_coma_latin1_bom_y_espacios_duros(): void
    {
        $contenido = "\u{FEFF}".str_replace(',', ';', self::ENCABEZADO)
            ."JUZGADO;ORDINARIA;VALLEDUPAR;VALLEDUPAR;CESAR;AGUSTÍN\u{A0}CODAZZI ;200134089002;JUZGADO 002 PROMISCUO MUNICIPAL DE AGUSTÍN CODAZZI;JUEZ FICTICIO;;;;;JUZGADO MUNICIPAL\u{A0};\n";
        $latin1 = mb_convert_encoding($contenido, 'Windows-1252', 'UTF-8');

        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $this->csv($latin1)])->assertSuccessful();

        $f = CatalogoDespacho::sole();
        $this->assertSame(['200134089002', 'AGUSTÍN CODAZZI', 'CESAR', 'VALLEDUPAR'], [$f->codigo, $f->municipio, $f->departamento, $f->distrito]);
    }

    public function test_reimportar_no_duplica_ni_borra_con_celdas_vacias(): void
    {
        $ruta = $this->csv($this->filas());
        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $ruta])->assertSuccessful();
        $vacio = $this->csv(self::ENCABEZADO."JUZGADO,ORDINARIA,,,,,080013110009,JUZGADO 009 DE FAMILIA DE BARRANQUILLA,,,,,,,\n", 'b.csv');

        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $vacio])
            ->expectsOutputToContain('completados: 0; nuevos: 0')
            ->assertSuccessful();

        $this->assertSame(2, CatalogoDespacho::count());
        $this->assertSame('BARRANQUILLA', CatalogoDespacho::where('codigo', '080013110009')->value('municipio'));
    }

    public function test_xlsx_pide_convertir_a_csv(): void
    {
        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $this->csv('PK', 'catalogo.xlsx')])
            ->expectsOutputToContain('Convierta el Excel a CSV')
            ->assertFailed();
        $this->assertSame(0, CatalogoDespacho::count());
    }

    public function test_sin_columnas_obligatorias_falla(): void
    {
        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $this->csv("TIPO,NOMBRE\nJUZGADO,X\n")])
            ->expectsOutputToContain('CODIGO DESPACHO')
            ->assertFailed();
    }

    public function test_archivo_inexistente_falla(): void
    {
        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $this->dir.'/no-existe.csv'])->assertFailed();
    }

    public function test_celdas_entre_comillas_con_saltos_de_linea(): void
    {
        $contenido = self::ENCABEZADO
            ."JUZGADO,ORDINARIA,BARRANQUILLA,BARRANQUILLA,ATLÁNTICO,BARRANQUILLA,080013110009,\"JUZGADO 009 DE FAMILIA, DE BARRANQUILLA\",JUEZ FICTICIO,\"CALLE FALSA 123\r\nPISO 4\nOFICINA 2\",6050000001,,,,\n"
            ."JUZGADO,ORDINARIA,SOLEDAD,SOLEDAD,ATLÁNTICO,SOLEDAD,087584003004,JUZGADO 004 CIVIL MUNICIPAL DE SOLEDAD,,,,,,,\n";

        $this->artisan('procesalia:importar-catalogo-archivo', ['ruta' => $this->csv($contenido)])
            ->expectsOutputToContain('Filas: 2; completados: 0; nuevos: 2')
            ->assertSuccessful();

        $this->assertSame('JUZGADO 009 DE FAMILIA, DE BARRANQUILLA', CatalogoDespacho::where('codigo', '080013110009')->value('nombre'));
        $this->assertSame('SOLEDAD', CatalogoDespacho::where('codigo', '087584003004')->value('municipio'));
        $this->assertStringNotContainsString('PISO', json_encode(CatalogoDespacho::all()->toArray()));
    }
}
