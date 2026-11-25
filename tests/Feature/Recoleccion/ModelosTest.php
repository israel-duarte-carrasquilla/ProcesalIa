<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
use App\Models\EstadoFuente;
use App\Models\IncidenteFuente;
use App\Models\Instancia;
use App\Models\Publicacion;
use App\Models\Revision;
use App\Models\Sujeto;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelosTest extends TestCase
{
    use RefreshDatabase;

    private function instancia(string $cod = '110013103001'): Instancia
    {
        $caso = Caso::firstOrCreate(['radicado_base' => '110013103001202300123']);

        return Instancia::create(['caso_id' => $caso->id, 'radicado' => '11001310300120230012300', 'cod_despacho' => $cod]);
    }

    private function actuacion(Instancia $i, int $id = 1): Actuacion
    {
        return Actuacion::create(['instancia_id' => $i->id, 'cpnu_id_reg_actuacion' => $id, 'nombre' => 'Auto']);
    }

    private function publicacion(Instancia $i, int $id = 1): Publicacion
    {
        $p = Publicacion::create([
            'portal_file_entry_id' => $id, 'titulo' => 'Estado', 'tipo' => 'estado', 'subida_at' => now(),
        ]);
        $p->casos()->attach($i->caso_id, ['instancia_id' => $i->id, 'asignacion' => 'automatica']);

        return $p;
    }

    public function test_instancia_sin_cod_despacho_lanza_excepcion(): void
    {
        $caso = Caso::create(['radicado_base' => '110013103001202300123']);

        $this->expectException(\DomainException::class);
        Instancia::create(['caso_id' => $caso->id, 'radicado' => '11001310300120230012300']);
    }

    public function test_instancia_con_cod_despacho_vacio_lanza_excepcion(): void
    {
        $caso = Caso::create(['radicado_base' => '110013103001202300123']);

        $this->expectException(\DomainException::class);
        Instancia::create(['caso_id' => $caso->id, 'radicado' => '11001310300120230012300', 'cod_despacho' => '  ']);
    }

    public function test_solo_portal_es_falso_por_defecto(): void
    {
        $this->assertFalse($this->instancia()->fresh()->solo_portal);
    }

    public function test_id_de_actuacion_cpnu_es_unico(): void
    {
        $i = $this->instancia();
        $this->actuacion($i, 5);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/cpnu_id_reg_actuacion/');
        Actuacion::create(['instancia_id' => $i->id, 'cpnu_id_reg_actuacion' => 5, 'nombre' => 'Otro']);
    }

    public function test_id_de_publicacion_portal_es_unico(): void
    {
        $i = $this->instancia();
        $this->publicacion($i, 7);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/portal_file_entry_id/');
        Publicacion::create(['portal_file_entry_id' => 7, 'titulo' => 'Otro', 'tipo' => 'otro', 'subida_at' => now()]);
    }

    public function test_id_de_sujeto_cpnu_es_unico(): void
    {
        $i = $this->instancia();
        $datos = ['instancia_id' => $i->id, 'cpnu_id_reg_sujeto' => 9, 'nombre' => 'Ana', 'nombre_normalizado' => 'ANA'];
        Sujeto::create($datos);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/cpnu_id_reg_sujeto/');
        Sujeto::create(['nombre' => 'Beto', 'nombre_normalizado' => 'BETO'] + $datos);
    }

    public function test_id_de_documento_cpnu_es_unico(): void
    {
        $a = $this->actuacion($this->instancia());
        $datos = ['actuacion_id' => $a->id, 'cpnu_id_reg_documento' => 3, 'nombre' => 'doc.pdf'];
        Documento::create($datos);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/cpnu_id_reg_documento/');
        Documento::create(['nombre' => 'otro.pdf'] + $datos);
    }

    public function test_relaciones_caso_instancia_actuacion_documento(): void
    {
        $i = $this->instancia();
        $a = $this->actuacion($i);
        $d = Documento::create(['actuacion_id' => $a->id, 'cpnu_id_reg_documento' => 1, 'nombre' => 'x.pdf']);

        $this->assertTrue($i->caso->instancias->first()->is($i));
        $this->assertTrue($i->actuaciones->first()->is($a));
        $this->assertTrue($a->documentos->first()->is($d));
        $this->assertTrue($d->actuacion->is($a));
    }

    public function test_publicaciones_y_actuaciones_se_vinculan_con_confianza(): void
    {
        $i = $this->instancia();
        $a = $this->actuacion($i);
        $p = $this->publicacion($i);

        $a->publicaciones()->attach($p->id, ['confianza' => 'por_revisar']);

        $this->assertSame('por_revisar', $a->publicaciones()->first()->pivot->confianza);
        $this->assertSame('por_revisar', $p->actuaciones()->first()->pivot->confianza);
        $this->assertTrue($p->actuaciones->first()->is($a));
    }

    public function test_error_mensaje_se_trunca_a_500(): void
    {
        $i = $this->instancia();
        $r = Revision::create([
            'fuente' => 'cpnu', 'caso_id' => $i->caso_id, 'inicio' => now(), 'resultado' => 'error',
            'error_tipo' => 'timeout', 'error_mensaje' => str_repeat('é', 800),
        ]);

        $this->assertSame(500, mb_strlen($r->fresh()->error_mensaje));
    }

    public function test_incidente_esta_abierto_mientras_no_tenga_fin(): void
    {
        $inc = IncidenteFuente::create(['fuente' => 'cpnu', 'inicio_at' => now()]);
        $this->assertTrue($inc->estaAbierto());

        $inc->update(['fin_at' => now(), 'duracion_segundos' => 60]);
        $this->assertFalse($inc->fresh()->estaAbierto());
    }

    public function test_pivot_no_permite_vincular_dos_veces_el_mismo_par(): void
    {
        $i = $this->instancia();
        $a = $this->actuacion($i);
        $p = $this->publicacion($i);
        $a->publicaciones()->attach($p->id, ['confianza' => 'alta']);

        $this->expectException(QueryException::class);
        $a->publicaciones()->attach($p->id, ['confianza' => 'por_revisar']);
    }

    public function test_no_se_borra_instancia_con_actuaciones(): void
    {
        $i = $this->instancia();
        $this->actuacion($i);

        $this->expectException(QueryException::class);
        $i->delete();
    }

    public function test_estado_fuente_incidente_abierto_y_null_al_borrar_incidente(): void
    {
        $inc = IncidenteFuente::create(['fuente' => 'portal', 'inicio_at' => now()]);
        $e = EstadoFuente::create(['fuente' => 'portal', 'incidente_abierto_id' => $inc->id]);

        $this->assertTrue($e->incidenteAbierto->is($inc));

        $inc->delete();
        $this->assertNull($e->fresh()->incidente_abierto_id);
    }

    public function test_caso_publicaciones_y_revisiones(): void
    {
        $i = $this->instancia();
        $p = $this->publicacion($i);
        $r = Revision::create(['fuente' => 'portal', 'caso_id' => $i->caso_id, 'inicio' => now(), 'resultado' => 'ok']);

        $this->assertTrue($i->caso->publicaciones->first()->is($p));
        $this->assertTrue($i->caso->revisiones->first()->is($r));
        $this->assertTrue($p->casos->first()->is($i->caso));
        $this->assertTrue($i->publicaciones->first()->is($p));
        $this->assertSame('automatica', $p->casos->first()->pivot->asignacion);
    }

    public function test_caso_publicacion_es_unico_por_publicacion_y_caso(): void
    {
        $i = $this->instancia();
        $p = $this->publicacion($i);

        $this->expectException(QueryException::class);
        $p->casos()->attach($i->caso_id, ['asignacion' => 'por_revisar']);
    }

    public function test_sujeto_pertenece_a_instancia(): void
    {
        $i = $this->instancia();
        $s = Sujeto::create(['instancia_id' => $i->id, 'cpnu_id_reg_sujeto' => 1, 'nombre' => 'Ana', 'nombre_normalizado' => 'ANA']);

        $this->assertTrue($s->instancia->is($i));
        $this->assertTrue($i->sujetos->first()->is($s));
    }
}
