<?php

namespace Tests\Feature\Recoleccion;

use App\Models\Actuacion;
use App\Models\Caso;
use App\Models\Documento;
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
        return Publicacion::create([
            'caso_id' => $i->caso_id, 'instancia_id' => $i->id, 'portal_file_entry_id' => $id,
            'titulo' => 'Estado', 'tipo' => 'estado', 'subida_at' => now(), 'asignacion' => 'automatica',
        ]);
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
        $this->actuacion($i, 5);
    }

    public function test_id_de_publicacion_portal_es_unico(): void
    {
        $i = $this->instancia();
        $this->publicacion($i, 7);
        $this->expectException(QueryException::class);
        $this->publicacion($i, 7);
    }

    public function test_id_de_sujeto_cpnu_es_unico(): void
    {
        $i = $this->instancia();
        $datos = ['instancia_id' => $i->id, 'cpnu_id_reg_sujeto' => 9, 'nombre' => 'Ana', 'nombre_normalizado' => 'ANA'];
        Sujeto::create($datos);
        $this->expectException(QueryException::class);
        Sujeto::create($datos);
    }

    public function test_id_de_documento_cpnu_es_unico(): void
    {
        $a = $this->actuacion($this->instancia());
        $datos = ['actuacion_id' => $a->id, 'cpnu_id_reg_documento' => 3, 'nombre' => 'doc.pdf'];
        Documento::create($datos);
        $this->expectException(QueryException::class);
        Documento::create($datos);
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
}
