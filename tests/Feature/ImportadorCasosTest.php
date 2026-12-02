<?php

namespace Tests\Feature;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Importacion\ImportadorCasos;
use App\Importacion\LectorListado;
use App\Models\Caso;
use App\Models\CatalogoDespacho;
use App\Models\Organizacion;
use App\Models\Seguimiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

class ImportadorCasosTest extends TestCase
{
    use RefreshDatabase, CreaEscenarios;

    private const LISTADO = __DIR__.'/../Fixtures/importacion/listado_chats.md';

    private function filasDe(string $grupo): array
    {
        return array_values(array_filter(
            (new LectorListado)->desdeMarkdownDeChats(self::LISTADO),
            fn ($f) => $f['grupo'] === $grupo,
        ));
    }

    private function escenario(): array
    {
        $org = $this->organizacionActiva('Chat Alfa');
        $admin = $this->usuarioDe($org, Rol::AdminOrganizacion);

        return [$org, $admin];
    }

    public function test_clasifica_cada_fila(): void
    {
        [$org, $admin] = $this->escenario();

        $r = app(ImportadorCasos::class)->importar($org, $admin, $this->filasDe('Chat Alfa'));

        $this->assertSame(5, $r->importadas());   // filas 1, 4, 6, 7, 8
        $this->assertSame(1, $r->repetidas());    // fila 2
        $this->assertSame(1, $r->revisar());      // fila 3
        $this->assertSame(1, $r->rechazadas());   // fila 5 (21 dígitos)
        // fila 4 (el radicado bueno) también se importa
        $estados = array_column($r->filas(), 'estado', 'fila');
        $this->assertSame('importada', $estados[4]);
        $this->assertSame('rechazada', $estados[5]);
        $motivo = collect($r->filas())->firstWhere('fila', 5)['motivo'];
        $this->assertStringContainsString('21', $motivo);
    }

    public function test_error_de_copia_va_a_revisar_con_sugerencia(): void
    {
        [$org, $admin] = $this->escenario();

        $r = app(ImportadorCasos::class)->importar($org, $admin, $this->filasDe('Chat Alfa'));

        $fila = collect($r->filas())->firstWhere('fila', 3);
        $this->assertSame('revisar', $fila['estado']);
        $this->assertSame('05001310300120240000200', $fila['sugerencia']);
        $this->assertDatabaseMissing('seguimiento_radicados', ['radicado' => '50013103001202400002000']);
        $this->assertDatabaseHas('seguimiento_radicados', ['radicado' => '05001310300120240000200']);
    }

    public function test_terminaciones_se_unen_en_un_caso(): void
    {
        [$org, $admin] = $this->escenario();

        $r = app(ImportadorCasos::class)->importar($org, $admin, $this->filasDe('Chat Alfa'));

        $estados = array_column($r->filas(), 'estado', 'fila');
        $this->assertSame('importada', $estados[6]);
        $this->assertSame('importada', $estados[7]);
        $caso = Caso::where('radicado_base', '050013103002202400001')->firstOrFail();
        $seg = Seguimiento::sinAislamiento()->where('caso_id', $caso->id)->get();
        $this->assertCount(1, $seg);
        $this->assertSame(2, DB::table('seguimiento_radicados')->where('seguimiento_id', $seg[0]->id)->count());
    }

    public function test_reimportar_no_duplica(): void
    {
        [$org, $admin] = $this->escenario();
        $filas = $this->filasDe('Chat Alfa');
        $importador = app(ImportadorCasos::class);

        $importador->importar($org, $admin, $filas);
        $casos = Caso::count();
        $segs = Seguimiento::sinAislamiento()->count();
        $rads = DB::table('seguimiento_radicados')->count();

        $r = app(ImportadorCasos::class)->importar($org, $admin, $filas);

        $this->assertSame(0, $r->importadas());
        $this->assertSame($casos, Caso::count());
        $this->assertSame($segs, Seguimiento::sinAislamiento()->count());
        $this->assertSame($rads, DB::table('seguimiento_radicados')->count());
    }

    public function test_abogado_email_asigna_si_pertenece_a_la_organizacion(): void
    {
        [$org, $admin] = $this->escenario();
        $abogado = $this->usuarioDe($org, Rol::Abogado);
        $filas = [
            ['fila' => 1, 'grupo' => '', 'radicado' => '05001310300120240000100', 'juzgado_referencia' => '', 'abogado_email' => $abogado->email],
            ['fila' => 2, 'grupo' => '', 'radicado' => '05001310300120240000200', 'juzgado_referencia' => '', 'abogado_email' => 'nadie@example.test'],
        ];

        $r = app(ImportadorCasos::class)->importar($org, $admin, $filas);

        $this->assertSame(2, $r->importadas());
        $this->assertSame(1, DB::table('asignaciones')->where('user_id', $abogado->id)->count());
        $this->assertNotEmpty(collect($r->filas())->firstWhere('fila', 2)['aviso']);
    }

    public function test_comando_crea_una_organizacion_por_chat(): void
    {
        $super = User::factory()->create();
        $super->forceFill(['rol' => Rol::Superadmin, 'organizacion_id' => null])->save();

        $this->artisan('procesalia:importar-listado', ['ruta' => self::LISTADO, '--por' => $super->email])
            ->assertSuccessful();

        $this->assertSame(2, Organizacion::count());
        foreach (['Chat Alfa', 'Chat Beta'] as $nombre) {
            $o = Organizacion::where('nombre', $nombre)->firstOrFail();
            $this->assertSame(EstadoOrganizacion::Activa, $o->estado);
            $this->assertSame('superadmin', $o->origen);
        }
        $this->assertSame(1, Caso::where('radicado_base', '050013103001202400001')->count());
        $this->assertSame(2, Seguimiento::sinAislamiento()->whereHas('caso', fn ($q) => $q->where('radicado_base', '050013103001202400001'))->count());

        // Reejecutar no crea otra organización ni duplica.
        $this->artisan('procesalia:importar-listado', ['ruta' => self::LISTADO, '--por' => $super->email])->assertSuccessful();
        $this->assertSame(2, Organizacion::count());
    }

    public function test_comando_rechaza_usuario_que_no_es_superadmin(): void
    {
        $admin = $this->usuarioDe($this->organizacionActiva('X'), Rol::AdminOrganizacion);

        $this->artisan('procesalia:importar-listado', ['ruta' => self::LISTADO, '--por' => $admin->email])
            ->assertFailed();
    }

    public function test_pagina_de_importacion_solo_para_admin_de_organizacion(): void
    {
        [$org, $admin] = $this->escenario();
        $abogado = $this->usuarioDe($org, Rol::Abogado);

        $this->actingAs($abogado)->get('/importacion')->assertForbidden();
        $this->actingAs($abogado)->post('/importacion')->assertForbidden();
        $this->actingAs($admin)->get('/importacion')->assertOk()->assertSee('CSV');
    }

    public function test_admin_sube_csv_e_importa_en_su_organizacion(): void
    {
        [$org, $admin] = $this->escenario();
        $otra = $this->organizacionActiva('Otra');
        $csv = "radicado;juzgado\n05001310300120240000100;J1\n05001310300120240000100;J1\n123;J2\n";
        $archivo = UploadedFile::fake()->createWithContent('casos.csv', $csv);

        $resp = $this->actingAs($admin)->post('/importacion', ['archivo' => $archivo]);

        $resp->assertOk()->assertSee('importada')->assertSee('repetida')->assertSee('rechazada');
        $this->assertSame(1, Seguimiento::sinAislamiento()->where('organizacion_id', $org->id)->count());
        $this->assertSame(0, Seguimiento::sinAislamiento()->where('organizacion_id', $otra->id)->count());
    }

    public function test_csv_con_codigo_de_juzgado_lo_guarda_confirmado(): void
    {
        [$org, $admin] = $this->escenario();
        foreach (['050013103001', '050014003007'] as $c) {
            CatalogoDespacho::create(['codigo' => $c, 'nombre' => "JUZGADO {$c}", 'fuente' => 'portal', 'activo' => true, ...CatalogoDespacho::columnasDeCodigo($c)]);
        }
        CatalogoDespacho::create(['codigo' => '050014003099', 'nombre' => 'JUZGADO INACTIVO', 'fuente' => 'portal', 'activo' => false, ...CatalogoDespacho::columnasDeCodigo('050014003099')]);
        // Con código válido, con 11 dígitos (Excel quitó el cero), inactivo, inexistente, mal formado y vacío.
        $csv = "radicado;codigo_despacho\n"
            ."05001310300120240000100;050013103001\n"
            ."05001310300120240000200;50014003007\n"
            ."05001310300120240000300;050014003099\n"
            ."05001310300120240000400;050014003555\n"
            ."05001310300120240000500;0500-1\n"
            ."05001310300120240000600;\n";
        $archivo = UploadedFile::fake()->createWithContent('casos.csv', $csv);

        $filas = (new LectorListado)->desdeCsv($archivo->getRealPath());
        $this->assertSame('050013103001', $filas[0]['codigo_despacho']);
        $this->assertNull($filas[5]['codigo_despacho']);

        $r = app(ImportadorCasos::class)->importar($org, $admin, $filas);

        $this->assertSame(['importada'], array_values(array_unique(array_column($r->filas(), 'estado'))));
        $confirmados = Seguimiento::sinAislamiento()->join('seguimiento_radicados', 'seguimiento_radicados.seguimiento_id', '=', 'seguimientos.id')
            ->orderBy('seguimiento_radicados.radicado')->pluck('seguimientos.cod_despacho_confirmado')->all();
        $this->assertSame(['050013103001', '050014003007', null, null, null, null], $confirmados);
        $avisos = array_column($r->filas(), 'aviso');
        $this->assertNull($avisos[0]);
        $this->assertNull($avisos[1]);
        foreach ([2, 3, 4] as $i) {
            $this->assertStringContainsString('se importó sin juzgado confirmado', (string) $avisos[$i]);
        }
        $this->assertNull($avisos[5]);
    }

    public function test_csv_sin_columna_de_codigo_importa_igual(): void
    {
        [$org, $admin] = $this->escenario();
        $archivo = UploadedFile::fake()->createWithContent('casos.csv', "radicado;juzgado\n05001310300120240000100;J1\n");

        $this->actingAs($admin)->post('/importacion', ['archivo' => $archivo])->assertOk()->assertSee('importada');
        $this->assertNull(Seguimiento::sinAislamiento()->sole()->cod_despacho_confirmado);
    }

    public function test_subida_rechaza_archivos_que_no_son_csv(): void
    {
        [$org, $admin] = $this->escenario();
        $archivo = UploadedFile::fake()->createWithContent('casos.xlsx', 'x');

        $this->actingAs($admin)->post('/importacion', ['archivo' => $archivo])->assertSessionHasErrors('archivo');
    }

    public function test_error_inesperado_no_filtra_detalles_internos(): void
    {
        [$org, $admin] = $this->escenario();
        $this->app->bind(SeguirCaso::class, fn () => new class extends SeguirCaso {
            public function ejecutar(Organizacion $org, User $por, Radicado $radicado, array $asignarA = [], ?string $alias = null, ?string $codDespachoConfirmado = null): Seguimiento
            {
                throw new \RuntimeException('SQLSTATE secret');
            }
        });
        $filas = [['fila' => 1, 'grupo' => '', 'radicado' => '05001310300120240000100', 'juzgado_referencia' => '']];

        $r = app(ImportadorCasos::class)->importar($org, $admin, $filas);

        $fila = $r->filas()[0];
        $this->assertSame('rechazada', $fila['estado']);
        $this->assertStringNotContainsString('SQLSTATE', $fila['motivo']);
        $this->assertStringContainsString('Error interno', $fila['motivo']);
    }

    public function test_subida_web_limita_a_1000_filas(): void
    {
        [$org, $admin] = $this->escenario();
        $csv = "radicado\n".str_repeat("x\n", 1001);

        $this->actingAs($admin)->post('/importacion', ['archivo' => UploadedFile::fake()->createWithContent('c.csv', $csv)])
            ->assertSessionHasErrors(['archivo' => 'El archivo supera 1.000 filas; divídalo.']);
        $this->assertSame(0, Seguimiento::sinAislamiento()->count());
    }
}
