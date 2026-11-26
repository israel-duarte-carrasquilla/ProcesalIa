<?php

namespace Tests\Unit\Dominio\Despachos;

use App\Dominio\Despachos\PrefijoEstado;
use App\Models\CatalogoDespacho;
use PHPUnit\Framework\TestCase;

/** Prefijos candidatos desde el catálogo, en el formato de los títulos del portal. Sintéticos. */
class PrefijoEstadoGenerarTest extends TestCase
{
    private function despacho(array $datos): CatalogoDespacho
    {
        return new CatalogoDespacho([
            'codigo' => '080013110009', 'nombre' => 'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA',
            'entidad' => 'JUZGADO DE CIRCUITO', 'especialidad' => 'FAMILIA', 'numero' => '009', 'municipio' => 'BARRANQUILLA',
            ...$datos,
        ]);
    }

    public function test_formato_del_portal_primero_y_variante_sin_guion(): void
    {
        $this->assertSame([
            'juzgado de circuito - familia 009 barranquilla',
            'juzgado de circuito familia 009 barranquilla',
        ], PrefijoEstado::generar($this->despacho([])));
    }

    public function test_sin_tildes_como_en_los_titulos_reales(): void
    {
        $c = PrefijoEstado::generar($this->despacho([
            'entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'numero' => '002', 'municipio' => 'AGUSTÍN CODAZZI',
        ]));
        $this->assertSame('juzgado municipal - promiscuo 002 agustin codazzi', $c[0]);
        foreach ($c as $p) {
            $this->assertDoesNotMatchRegularExpression('/[áéíóúü]/u', $p);
        }
    }

    public function test_ene_sin_tilde_y_con_ene(): void
    {
        $c = PrefijoEstado::generar($this->despacho(['entidad' => 'JUZGADO DE PEQUEÑAS CAUSAS', 'especialidad' => 'CIVIL', 'municipio' => 'PEÑOL']));
        $this->assertSame('juzgado de pequenas causas - civil 009 penol', $c[0]);
        $this->assertContains('juzgado de pequeñas causas - civil 009 peñol', $c);
    }

    public function test_especialidad_de_dos_palabras_con_el_numero_en_medio(): void
    {
        // Variante real: "juzgado de circuito civil 002 mixto barranquilla".
        $c = PrefijoEstado::generar($this->despacho(['especialidad' => 'CIVIL MIXTO', 'numero' => '002']));
        $this->assertSame('juzgado de circuito - civil mixto 002 barranquilla', $c[0]);
        $this->assertContains('juzgado de circuito civil 002 mixto barranquilla', $c);
        $this->assertContains('juzgado de circuito - civil 002 mixto barranquilla', $c);
        $this->assertSame(array_values(array_unique($c)), $c);
    }

    public function test_sin_municipio_lo_toma_del_nombre_del_despacho(): void
    {
        $c = PrefijoEstado::generar($this->despacho(['municipio' => null, 'nombre' => 'JUZGADO 032 PENAL DEL CIRCUITO CON FUNCIÓN DE CONOCIMIENTO DE BOGOTÁ, D.C.',
            'especialidad' => 'PENAL', 'numero' => '032']));
        $this->assertSame('juzgado de circuito - penal 032 bogota', $c[0]);
    }

    public function test_bogota_dc_del_archivo(): void
    {
        $this->assertSame('juzgado de circuito - familia 009 bogota', PrefijoEstado::generar($this->despacho(['municipio' => 'BOGOTÁ, D.C.']))[0]);
    }

    public function test_sin_entidad_especialidad_o_numero_no_hay_candidatos(): void
    {
        $this->assertSame([], PrefijoEstado::generar($this->despacho(['entidad' => null])));
        $this->assertSame([], PrefijoEstado::generar($this->despacho(['especialidad' => ' '])));
        // Tribunales y cortes (número 000): sus títulos no llevan número ni siempre ciudad.
        $this->assertSame([], PrefijoEstado::generar($this->despacho(['entidad' => 'TRIBUNAL SUPERIOR', 'numero' => '000'])));
    }

    public function test_el_prefijo_generado_es_el_que_lee_de_titulo(): void
    {
        $p = PrefijoEstado::generar($this->despacho([]))[0];
        $this->assertSame(['prefijo' => $p, 'fecha' => '2026-11-26'], PrefijoEstado::deTitulo($p.'_26-11-2026 (1).pdf'));
    }

    public function test_titulos_de_estado_sin_nombre_del_juzgado(): void
    {
        foreach (['ESTADO 168 DE NOVIEMBRE 18 DEL 2026 (1).pdf', 'Estado N 0116 Julio 23 de 2026.pdf', 'ESTADO N 53 ABRIL 14 DE 2026.pdf'] as $t) {
            $this->assertTrue(PrefijoEstado::sinNombreDeJuzgado($t), $t);
        }
        foreach ([
            'juzgado de circuito - familia 009 barranquilla_26-11-2026 (1).pdf',
            'estado 065 juzgado de circuito - familia 001 barranquilla_25-11-2026 (1).pdf',
            'Estado No. 96 De Martes, 16 De Junio De 2026 tribunal superior sala civil-familia_16-06-2026.pdf',
            'ESTADO 12 JUZGADO 006 DE FAMILIA DE CALI NOVIEMBRE 18.pdf',
            'AUTO ADMITE DEMANDA.pdf',
        ] as $t) {
            $this->assertFalse(PrefijoEstado::sinNombreDeJuzgado($t), $t);
        }
    }

    public function test_municipio_de_varias_palabras_desde_el_nombre(): void
    {
        $this->assertSame(['SAN JOSE DE LA MONTANA', 'SAN JOSE'], PrefijoEstado::municipiosDelNombre('JUZGADO 001 PROMISCUO MUNICIPAL DE SAN JOSÉ DE LA MONTAÑA'));
        $this->assertSame(['CARTAGENA DE INDIAS', 'CARTAGENA'], PrefijoEstado::municipiosDelNombre('JUZGADO 009 DE FAMILIA DE CARTAGENA DE INDIAS'));
        $c = PrefijoEstado::generar($this->despacho(['municipio' => null, 'nombre' => 'JUZGADO 001 PROMISCUO MUNICIPAL DE SAN JOSÉ DE LA MONTAÑA',
            'entidad' => 'JUZGADO MUNICIPAL', 'especialidad' => 'PROMISCUO', 'numero' => '001']));
        $this->assertSame('juzgado municipal - promiscuo 001 san jose de la montana', $c[0]);
        $this->assertContains('juzgado municipal - promiscuo 001 san jose', $c);
    }

    public function test_el_municipio_del_catalogo_manda_sobre_el_nombre(): void
    {
        $c = PrefijoEstado::generar($this->despacho(['municipio' => 'CARTAGENA', 'nombre' => 'JUZGADO 009 DE FAMILIA DE CARTAGENA DE INDIAS']));
        $this->assertSame(['juzgado de circuito - familia 009 cartagena', 'juzgado de circuito familia 009 cartagena'], $c);
    }
}
