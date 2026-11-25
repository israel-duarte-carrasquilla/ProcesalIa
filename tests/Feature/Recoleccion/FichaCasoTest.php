<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\Caso;
use App\Models\Documento;
use App\Models\Instancia;
use App\Models\Revision;
use App\Models\Sujeto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;
use Tests\TestCase;

/** Datos sintéticos: ningún radicado ni nombre es real. */
class FichaCasoTest extends TestCase
{
    use CreaEscenarios, EscenarioFicha, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFicha();
    }

    public function test_no_muestra_instancias_de_terminaciones_no_seguidas(): void
    {
        $this->actuacion($this->propia, ['nombre' => 'Auto Visible']);
        $this->actuacion($this->ajena, ['nombre' => 'Auto De La Otra Terminacion']);

        $this->ver()->assertOk()
            ->assertSee('JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA')
            ->assertSee('Auto Visible')
            ->assertDontSee('TRIBUNAL DE PRUEBA SALA AJENA')
            ->assertDontSee('Auto De La Otra Terminacion')
            ->assertDontSee(self::NO_SEGUIDO);
    }

    public function test_caso_solo_portal_sin_instancias_muestra_aviso_y_publicaciones_sin_asignar(): void
    {
        Instancia::query()->delete();
        $this->seg->caso->forceFill(['solo_portal' => true])->save();
        $this->publicacion(null, 'Estado del portal sin instancia');

        $this->ver()->assertOk()
            ->assertSee('No encontrado en Consulta de Procesos (CPNU); se vigila solo en Publicaciones Procesales')
            ->assertSee('Estado del portal sin instancia')
            ->assertDontSee('Aún sin información de instancias.');
    }

    public function test_caso_sin_instancias_que_no_es_solo_portal_no_muestra_el_aviso(): void
    {
        Instancia::query()->delete();

        $this->ver()->assertOk()
            ->assertSee('Aún sin información de instancias.')
            ->assertDontSee('No encontrado en Consulta de Procesos');
    }

    public function test_caso_solo_portal_con_instancias_seguidas_no_muestra_el_aviso(): void
    {
        $this->seg->caso->forceFill(['solo_portal' => true])->save();

        $this->ver()->assertOk()
            ->assertSee('JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA')
            ->assertDontSee('No encontrado en Consulta de Procesos');
    }

    public function test_publicaciones_ajenas_no_se_muestran(): void
    {
        $otroCaso = Caso::create(['radicado_base' => '050013103002202400009']);
        $this->publicacion($this->propia, 'PDF de la instancia seguida');
        $this->publicacion(null, 'PDF sin asignar del caso');
        $this->publicacion($this->ajena, 'PDF de la otra terminacion');
        $this->publicacion(null, 'PDF de otro caso', [], $otroCaso->id);

        $this->ver()->assertOk()
            ->assertSee('PDF de la instancia seguida')
            ->assertSeeInOrder(['Publicaciones sin asignar', 'PDF sin asignar del caso'])
            ->assertDontSee('PDF de la otra terminacion')
            ->assertDontSee('PDF de otro caso');
    }

    public function test_por_confirmar_visible_y_origenes_en_espanol(): void
    {
        $this->actuacion($this->propia, ['nombre' => 'Auto Sin Fecha', 'fecha_fijacion_origen' => 'por_confirmar']);
        $this->actuacion($this->propia, [
            'nombre' => 'Auto Fija Fecha',
            'fecha_fijacion' => '2026-05-19',
            'fecha_fijacion_origen' => 'cpnu_fijacion',
            'fecha_fijacion_ambigua' => true,
            'numero_estado' => '047',
            'termino_inicio' => '2026-05-20',
            'termino_fin' => '2026-05-26',
        ]);
        $this->actuacion($this->propia, ['nombre' => 'Fijacion Estado', 'es_fijacion_estado' => true, 'fecha_fijacion_origen' => 'propia']);

        $this->ver()->assertOk()
            ->assertSee('Por confirmar')
            ->assertSee('Fijación en CPNU')
            ->assertSee('Fecha dudosa')
            ->assertSee('19/05/2026')
            ->assertDontSee('18/05/2026 19:00') // la fecha sin hora nunca pasa por la zona horaria
            ->assertSee('047')
            ->assertSee('20/05/2026 – 26/05/2026')
            ->assertSee('Propia')
            ->assertSee('data-tipo="fijacion-estado"', false);
    }

    public function test_fechas_sin_hora_no_se_corren_un_dia(): void
    {
        $this->actuacion($this->propia, ['fecha_actuacion' => '2026-05-01', 'fecha_fijacion' => '2026-05-04', 'fecha_fijacion_origen' => 'portal_estado']);

        $this->ver()->assertOk()
            ->assertSee('01/05/2026')
            ->assertSee('04/05/2026')
            ->assertSee('Estado del portal')
            ->assertDontSee('30/04/2026')
            ->assertDontSee('03/05/2026');
    }

    public function test_cabecera_partes_y_ultima_revision_en_bogota(): void
    {
        $this->propia->update([
            'ponente' => 'MAGISTRADA DE PRUEBA',
            'clase_proceso' => 'Verbal',
            'tipo_proceso' => 'Declarativo',
            'es_privado' => true,
            'solo_portal' => true,
        ]);
        Sujeto::create([
            'instancia_id' => $this->propia->id, 'cpnu_id_reg_sujeto' => 1, 'tipo_sujeto' => 'Demandante',
            'nombre' => 'PERSONA FICTICIA UNO', 'nombre_normalizado' => 'PERSONA FICTICIA UNO', 'identificacion_fuente' => 'CC 0000',
        ]);
        Revision::create(['fuente' => 'cpnu', 'caso_id' => $this->seg->caso_id, 'inicio' => '2026-11-25 15:00:00', 'resultado' => 'ok']);
        Revision::create(['fuente' => 'cpnu', 'caso_id' => $this->seg->caso_id, 'inicio' => '2026-11-24 15:00:00', 'resultado' => 'ok']);

        $this->ver()->assertOk()
            ->assertSee('MAGISTRADA DE PRUEBA')
            ->assertSee('Verbal')
            ->assertSee('Declarativo')
            ->assertSee('Proceso privado')
            ->assertSee('Proceso privado en Consulta de Procesos: sus actuaciones no son públicas; se vigila en Publicaciones Procesales.')
            ->assertSee('Solo portal')
            ->assertSeeInOrder(['Demandante', 'PERSONA FICTICIA UNO', 'CC 0000'])
            ->assertSee('25/11/2026 10:00')
            ->assertDontSee('24/11/2026 10:00');
    }

    public function test_documentos_con_confianza_y_enlaces_filtrados(): void
    {
        $act = $this->actuacion($this->propia, ['nombre' => 'Auto Con Documentos', 'con_documentos' => true]);
        Documento::create([
            'actuacion_id' => $act->id, 'cpnu_id_reg_documento' => 1, 'nombre' => 'documento-cpnu.pdf',
            'url_descarga' => 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2/Descarga/Documento/1',
        ]);
        $pubBuena = $this->publicacion($this->propia, 'Auto portal bueno', ['url_pdf' => 'https://publicacionesprocesales.ramajudicial.gov.co/documents/1/2/a.pdf']);
        $pubMala = $this->publicacion($this->propia, 'Auto portal raro', ['url_pdf' => 'https://ejemplo.com/b.pdf']);
        $act->publicaciones()->attach($pubBuena->id, ['confianza' => 'alta']);
        $act->publicaciones()->attach($pubMala->id, ['confianza' => 'por_revisar']);

        $r = $this->ver()->assertOk()
            ->assertSeeInOrder(['documento-cpnu.pdf', 'Seguro'])
            ->assertSeeInOrder(['Auto portal bueno', 'Alta'])
            ->assertSeeInOrder(['Auto portal raro', 'Por revisar'])
            ->assertSee('href="https://consultaprocesos.ramajudicial.gov.co:448/api/v2/Descarga/Documento/1" target="_blank" rel="noopener noreferrer nofollow"', false)
            ->assertSee('href="https://publicacionesprocesales.ramajudicial.gov.co/documents/1/2/a.pdf" target="_blank" rel="noopener noreferrer nofollow"', false)
            ->assertDontSee('ejemplo.com', false);

        // Todo enlace externo lleva target y rel.
        preg_match_all('/<a [^>]*href="https:\/\/[^"]*ramajudicial[^"]*"[^>]*>/', $r->getContent(), $m);
        $this->assertNotEmpty($m[0]);
        foreach ($m[0] as $a) {
            $this->assertStringContainsString('rel="noopener noreferrer nofollow"', $a);
        }
    }

    public function test_nombres_se_escapan(): void
    {
        Sujeto::create([
            'instancia_id' => $this->propia->id, 'cpnu_id_reg_sujeto' => 2, 'tipo_sujeto' => 'Demandado',
            'nombre' => '<script>alert(1)</script>', 'nombre_normalizado' => 'SCRIPT',
        ]);
        $this->actuacion($this->propia, ['nombre' => '<img src=x onerror=alert(2)>']);

        $this->ver()->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<img src=x', false);
    }

    public function test_abogado_no_asignado_recibe_404(): void
    {
        $abogado = $this->usuarioDe($this->org, Rol::Abogado);

        $this->ver($abogado)->assertNotFound();
        $this->actingAs($abogado)->get("/casos/{$this->seg->id}/instancias/{$this->propia->id}")->assertNotFound();

        $this->seg->asignados()->attach($abogado->id);
        $this->ver($abogado)->assertOk()->assertSee('JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA');
        $this->actingAs($abogado)->get("/casos/{$this->seg->id}/instancias/{$this->propia->id}")->assertOk();
    }

    public function test_otra_organizacion_no_ve_la_ficha(): void
    {
        $otra = $this->organizacionActiva('Otra');
        $intruso = $this->usuarioDe($otra, Rol::AdminOrganizacion);

        $this->ver($intruso)->assertNotFound();
        $this->actingAs($intruso)->get("/casos/{$this->seg->id}/instancias/{$this->propia->id}")->assertNotFound();
    }

    public function test_ficha_muestra_50_actuaciones_y_enlace_ver_todas(): void
    {
        for ($n = 1; $n <= 55; $n++) {
            $this->actuacion($this->propia, ['nombre' => sprintf('Actuacion numero %03d', $n), 'cons_actuacion' => $n]);
        }

        $r = $this->ver()->assertOk()
            ->assertSee('Actuacion numero 055')
            ->assertSee('Actuacion numero 006')
            ->assertDontSee('Actuacion numero 005')
            ->assertSeeInOrder(['Actuacion numero 055', 'Actuacion numero 054'])
            ->assertSee(route('casos.instancias.show', [$this->seg, $this->propia]), false)
            ->assertSee('Ver todas (55)');
        $this->assertSame(50, substr_count($r->getContent(), 'data-actuacion='));
    }

    public function test_sin_mas_de_50_no_hay_enlace_ver_todas(): void
    {
        $this->actuacion($this->propia);

        $this->ver()->assertOk()->assertDontSee('Ver todas');
    }

    public function test_ver_todas_pagina_de_a_100(): void
    {
        for ($n = 1; $n <= 105; $n++) {
            $this->actuacion($this->propia, ['nombre' => sprintf('Actuacion numero %03d', $n), 'cons_actuacion' => $n]);
        }
        $url = "/casos/{$this->seg->id}/instancias/{$this->propia->id}";

        $p1 = $this->actingAs($this->admin)->get($url)->assertOk()
            ->assertSee('JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA')
            ->assertSee('Actuacion numero 105')
            ->assertDontSee('Actuacion numero 005');
        $this->assertSame(100, substr_count($p1->getContent(), 'data-actuacion='));

        $p2 = $this->actingAs($this->admin)->get($url.'?page=2')->assertOk()->assertSee('Actuacion numero 005');
        $this->assertSame(5, substr_count($p2->getContent(), 'data-actuacion='));
    }

    public function test_ver_todas_de_instancia_no_seguida_o_de_otro_caso_es_404(): void
    {
        $otroCaso = Caso::create(['radicado_base' => '050013103002202400009']);
        $deOtroCaso = Instancia::create(['caso_id' => $otroCaso->id, 'radicado' => '05001310300220240000900', 'cod_despacho' => '050013103002']);

        $this->actingAs($this->admin)->get("/casos/{$this->seg->id}/instancias/{$this->ajena->id}")->assertNotFound();
        $this->actingAs($this->admin)->get("/casos/{$this->seg->id}/instancias/{$deOtroCaso->id}")->assertNotFound();
        $this->actingAs($this->admin)->get("/casos/{$this->seg->id}/instancias/999999")->assertNotFound();
        $this->actingAs($this->admin)->get("/casos/{$this->seg->id}/instancias/abc")->assertNotFound();
    }

    public function test_consultas_no_crecen_con_actuaciones_ni_instancias(): void
    {
        $this->ver()->assertOk(); // calienta cachés (franja de fuentes)

        $sembrar = function (Instancia $inst, int $cuantas) {
            for ($n = 0; $n < $cuantas; $n++) {
                $a = $this->actuacion($inst, ['con_documentos' => true]);
                Documento::create(['actuacion_id' => $a->id, 'cpnu_id_reg_documento' => $this->siguienteId++, 'nombre' => 'doc.pdf']);
                $p = $this->publicacion($inst, 'PDF '.$n);
                $a->publicaciones()->attach($p->id, ['confianza' => 'alta']);
                $this->publicacion(null, 'PDF sin asignar '.$n);
                Sujeto::create([
                    'instancia_id' => $inst->id, 'cpnu_id_reg_sujeto' => $this->siguienteId++,
                    'nombre' => 'PARTE '.$n, 'nombre_normalizado' => 'PARTE '.$n,
                ]);
            }
        };
        $contar = function (string $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $urls = [
            '/casos/'.$this->seg->id,
            "/casos/{$this->seg->id}/instancias/{$this->propia->id}",
            "/casos/{$this->seg->id}/publicaciones-sin-asignar",
        ];

        // 1 instancia, 5 actuaciones.
        $sembrar($this->propia, 5);
        $pequeno = array_map($contar, $urls);

        // 3 instancias seguidas, 40 actuaciones cada una.
        $sembrar($this->propia, 35);
        foreach (['05001310300120240000102' => '050012203001', '05001310300120240000103' => '050012203002'] as $rad => $cod) {
            $this->seguir($this->org, $this->admin, $rad);
            $sembrar($this->instancia($rad, $cod, 'DESPACHO '.$cod), 40);
        }
        $grande = array_map($contar, $urls);

        $this->assertSame(3, $this->seg->instancias()->count());
        $this->assertSame($pequeno, $grande);
    }
}
