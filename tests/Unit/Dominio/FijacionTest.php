<?php

namespace Tests\Unit\Dominio;

use App\Dominio\Fijacion\ActuacionDatos;
use App\Dominio\Fijacion\CalculadoraFijacion;
use App\Dominio\Fijacion\PublicacionDatos;
use App\Dominio\Fijacion\ReglaFijacion;
use App\Dominio\Fijacion\ResultadoFijacion;
use App\Dominio\Fijacion\VinculadorPublicaciones;
use PHPUnit\Framework\TestCase;

/**
 * Casos del spec 6.5 sobre un ejemplo real anonimizado (una instancia).
 */
class FijacionTest extends TestCase
{
    private function act(
        int $id,
        string $nombre,
        ?string $fechaActuacion,
        ?string $fechaRegistro,
        ?string $fechaInicial = null,
        ?string $fechaFinal = null,
        bool $conDocumentos = false,
        bool $tieneDocumentoCpnu = false,
    ): ActuacionDatos {
        return new ActuacionDatos($id, $nombre, $fechaActuacion, $fechaRegistro, $fechaInicial, $fechaFinal, $conDocumentos, $tieneDocumentoCpnu);
    }

    private function pub(
        int $id,
        string $tipo,
        string $titulo,
        ?string $subidaAt,
        ?string $fechaFijacionEstado = null,
        ?string $numeroEstado = null,
        ?string $extracto = null,
    ): PublicacionDatos {
        return new PublicacionDatos($id, $tipo, $titulo, $extracto, $subidaAt, $fechaFijacionEstado, $numeroEstado);
    }

    /** @return ActuacionDatos[] */
    private function actuacionesEjemplo(): array
    {
        return [
            $this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16', null, null, true),
            $this->act(2, 'Auto Ordena', '2026-04-08', '2026-05-16', null, null, true),
            $this->act(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
            $this->act(4, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
            $this->act(5, 'Auto Fija Fecha', '2026-05-06', '2026-05-10', '2026-05-11', '2026-05-11', true),
            $this->act(6, 'Fijacion Estado', '2026-05-11', '2026-05-10', '2026-05-11', '2026-05-11'),
            $this->act(7, 'Fijación En Lista (5) Dias', '2024-12-18', '2024-12-17', '2024-12-18', '2025-01-15'),
            $this->act(8, 'Agregar Memorial', '2026-03-02', '2026-03-02'),
        ];
    }

    /** @return PublicacionDatos[] */
    private function publicacionesEjemplo(): array
    {
        return [
            $this->pub(101, 'estado', 'ESTADO 047 juzgado de prueba 001 ciudad_19-05-2026.pdf', '2026-05-18 09:17', '2026-05-19', '047'),
            $this->pub(102, 'providencia', 'AutoOrdenaOficiar.pdf', '2026-05-18 09:17'),
            $this->pub(103, 'providencia', 'AutoOrdenaRequerir.pdf', '2026-05-18 09:17'),
            $this->pub(104, 'estado', 'ESTADO 045 juzgado de prueba 001 ciudad_11-05-2026.pdf', '2026-05-10 12:45', '2026-05-11', '045'),
            $this->pub(105, 'providencia', 'AutoFijaFecha.pdf', '2026-05-10 12:45'),
        ];
    }

    /** @return array<int, ResultadoFijacion> */
    private function resultadosEjemplo(): array
    {
        return (new CalculadoraFijacion())->calcular($this->actuacionesEjemplo(), $this->publicacionesEjemplo())->resultados;
    }

    public function test_dos_auto_ordena_quedan_fijados_el_19_de_mayo_por_cpnu(): void
    {
        $r = $this->resultadosEjemplo();

        foreach ([1, 2] as $id) {
            $this->assertSame('2026-05-19', $r[$id]->fecha);
            $this->assertSame(ResultadoFijacion::ORIGEN_CPNU, $r[$id]->origen);
            $this->assertFalse($r[$id]->ambigua);
            $this->assertSame('047', $r[$id]->numeroEstado);
        }
    }

    public function test_estado_subido_el_18_fija_el_19_nunca_el_18(): void
    {
        $r = $this->resultadosEjemplo();

        $this->assertNotSame('2026-05-18', $r[1]->fecha);
        $this->assertSame('2026-05-19', $r[1]->fecha);

        $fechasPub = (new CalculadoraFijacion())->calcular($this->actuacionesEjemplo(), $this->publicacionesEjemplo())->fechasPublicaciones;
        $this->assertSame('2026-05-19', $fechasPub[101]);
        $this->assertSame('2026-05-19', $fechasPub[102]);
        $this->assertSame('2026-05-19', $fechasPub[103]);
        $this->assertSame('2026-05-11', $fechasPub[105]);
    }

    public function test_auto_fija_fecha_por_cpnu_y_sus_fechas_no_son_termino(): void
    {
        $r = $this->resultadosEjemplo()[5];

        $this->assertSame('2026-05-11', $r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_CPNU, $r->origen);
        $this->assertSame('045', $r->numeroEstado);
        $this->assertNull($r->terminoInicial);
        $this->assertNull($r->terminoFinal);
    }

    public function test_fijacion_en_lista_conserva_su_termino_real(): void
    {
        $r = $this->resultadosEjemplo()[7];

        $this->assertSame('2024-12-18', $r->terminoInicial);
        $this->assertSame('2025-01-15', $r->terminoFinal);
        // Sin "Fijacion Estado" con su fechaRegistro ni estado del portal: por confirmar.
        $this->assertNull($r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r->origen);
    }

    public function test_fijacion_estado_toma_su_propia_fecha_inicial(): void
    {
        $r = $this->resultadosEjemplo();

        $this->assertSame('2026-05-19', $r[3]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_PROPIA, $r[3]->origen);
        $this->assertSame('2026-05-11', $r[6]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_PROPIA, $r[6]->origen);
        $this->assertNull($r[6]->terminoInicial);
    }

    public function test_fijacion_estado_sin_fecha_inicial_usa_fecha_actuacion_solo_para_si_misma(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, '  FIJACIÓN   estado ', '2026-05-19', '2026-05-16'),
            $this->act(2, 'Auto Ordena', '2026-05-14', '2026-05-16'),
        ], [])->resultados;

        $this->assertSame('2026-05-19', $r[1]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_PROPIA, $r[1]->origen);
        // El respaldo fechaActuacion no se propaga en el paso 1.
        $this->assertNull($r[2]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r[2]->origen);
    }

    public function test_fijacion_anterior_al_auto_se_descarta(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Ordena', '2026-05-16', '2026-05-16'),
            $this->act(2, 'Fijacion Estado', '2026-05-15', '2026-05-16', '2026-05-15', '2026-05-15'),
        ], [])->resultados;

        $this->assertNotSame('2026-05-15', $r[1]->fecha);
        $this->assertNull($r[1]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r[1]->origen);
    }

    public function test_fijacion_anterior_al_auto_se_descarta_y_queda_la_posterior(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Ordena', '2026-05-16', '2026-05-16'),
            $this->act(2, 'Fijacion Estado', '2026-05-15', '2026-05-16', '2026-05-15', '2026-05-15'),
            $this->act(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ], [])->resultados;

        $this->assertSame('2026-05-19', $r[1]->fecha);
        $this->assertFalse($r[1]->ambigua);
    }

    public function test_fijacion_descartada_tampoco_se_toma_como_termino(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Fija Fecha', '2026-05-16', '2026-05-16', '2026-05-15', '2026-05-15'),
            $this->act(3, 'Fijacion Estado', 'x', '2026-05-16', '2026-05-15', '2026-05-15'),
            $this->act(4, 'Fijacion Estado', 'x', '2026-05-16', '2026-05-19', '2026-05-19'),
        ], [])->resultados;

        $this->assertSame('2026-05-19', $r[1]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_CPNU, $r[1]->origen);
        $this->assertFalse($r[1]->ambigua);
        $this->assertNull($r[1]->terminoInicial);
        $this->assertNull($r[1]->terminoFinal);
    }

    public function test_ambigua_no_toma_como_termino_una_fecha_de_fijacion_candidata(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Fija Fecha', '2026-05-06', '2026-05-16', '2026-05-19', '2026-05-19'),
            $this->act(2, 'Fijacion Estado', '2026-05-17', '2026-05-16', '2026-05-17', '2026-05-17'),
            $this->act(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ], [])->resultados;

        $this->assertSame('2026-05-17', $r[1]->fecha);
        $this->assertTrue($r[1]->ambigua);
        $this->assertNull($r[1]->terminoInicial);
        $this->assertNull($r[1]->terminoFinal);
    }

    public function test_portal_con_lote_de_dos_estados_con_fechas_distintas_queda_por_confirmar(): void
    {
        $calculo = (new CalculadoraFijacion())->calcular(
            [$this->act(1, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true, true)],
            [
                $this->pub(201, 'estado', 'ESTADO 050_04-06-2026.pdf', '2026-06-03 08:05', '2026-06-04', '050'),
                $this->pub(202, 'estado', 'ESTADO 051_05-06-2026.pdf', '2026-06-03 08:05', '2026-06-05', '051'),
                $this->pub(203, 'providencia', 'AutoRequiere.pdf', '2026-06-03 08:05'),
            ],
            [1 => [203]],
        );

        $this->assertNull($calculo->resultados[1]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $calculo->resultados[1]->origen);
        $this->assertNull($calculo->fechasPublicaciones[203]);
    }

    public function test_memorial_sin_fijacion_ni_estado_queda_por_confirmar(): void
    {
        $r = $this->resultadosEjemplo()[8];

        $this->assertNull($r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r->origen);
        $this->assertNull($r->numeroEstado);
    }

    public function test_actuacion_sin_fecha_registro_queda_por_confirmar(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Ordena', '2026-05-14', null),
            $this->act(2, 'Fijacion Estado', '2026-05-19', null, '2026-05-19', '2026-05-19'),
        ], [])->resultados;

        $this->assertNull($r[1]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r[1]->origen);
    }

    public function test_providencia_del_lote_con_estado_da_fecha_portal(): void
    {
        $actuaciones = [
            $this->act(1, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true, true),
        ];
        $publicaciones = [
            $this->pub(201, 'estado', 'ESTADO 050 juzgado de prueba_04-06-2026.pdf', '2026-06-03 08:05', '2026-06-04', '050'),
            $this->pub(202, 'providencia', 'AutoRequiere.pdf', '2026-06-03 08:05'),
        ];

        $calculo = (new CalculadoraFijacion())->calcular($actuaciones, $publicaciones, [1 => [202]]);
        $r = $calculo->resultados[1];

        $this->assertSame('2026-06-04', $r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_PORTAL, $r->origen);
        $this->assertSame('050', $r->numeroEstado);
        // Ya tiene vínculo seguro por CPNU: el vinculador no la toca.
        $this->assertSame([], $calculo->vinculos);
    }

    public function test_portal_exige_misma_subida_exacta(): void
    {
        $publicaciones = [
            $this->pub(201, 'estado', 'ESTADO 050_04-06-2026.pdf', '2026-06-03 08:05', '2026-06-04', '050'),
            $this->pub(202, 'providencia', 'AutoRequiere.pdf', '2026-06-03 08:06'),
        ];

        $r = (new CalculadoraFijacion())->calcular(
            [$this->act(1, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true, true)],
            $publicaciones,
            [1 => [202]],
        )->resultados[1];

        $this->assertNull($r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r->origen);
    }

    public function test_cpnu_tiene_prioridad_sobre_portal(): void
    {
        $actuaciones = [
            $this->act(1, 'Auto Requiere', '2026-06-01', '2026-06-02', null, null, true, true),
            $this->act(2, 'Fijacion Estado', '2026-06-05', '2026-06-02', '2026-06-05', '2026-06-05'),
        ];
        $publicaciones = [
            $this->pub(201, 'estado', 'ESTADO 050_04-06-2026.pdf', '2026-06-03 08:05', '2026-06-04', '050'),
            $this->pub(202, 'providencia', 'AutoRequiere.pdf', '2026-06-03 08:05'),
        ];

        $r = (new CalculadoraFijacion())->calcular($actuaciones, $publicaciones, [1 => [202]])->resultados[1];

        $this->assertSame('2026-06-05', $r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_CPNU, $r->origen);
        $this->assertNull($r->numeroEstado); // ningún estado del portal con fecha 05-jun
    }

    public function test_fijaciones_con_misma_fecha_registro_y_fechas_distintas_se_marcan_ambiguas(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            $this->act(2, 'Fijacion Estado', '2026-05-20', '2026-05-16', '2026-05-20', '2026-05-20'),
            $this->act(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ], [])->resultados;

        $this->assertSame('2026-05-19', $r[1]->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_CPNU, $r[1]->origen);
        $this->assertTrue($r[1]->ambigua);
    }

    public function test_numero_estado_nulo_si_varios_estados_coinciden(): void
    {
        $r = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            $this->act(2, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ], [
            $this->pub(301, 'estado', 'ESTADO 047_19-05-2026.pdf', '2026-05-18 09:17', '2026-05-19', '047'),
            $this->pub(302, 'estado', 'ESTADO 048_19-05-2026.pdf', '2026-05-18 15:00', '2026-05-19', '048'),
        ])->resultados;

        $this->assertSame('2026-05-19', $r[1]->fecha);
        $this->assertNull($r[1]->numeroEstado);
    }

    public function test_texto_libre_no_da_fecha(): void
    {
        $r = (new CalculadoraFijacion())->calcular(
            [$this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16')],
            [$this->pub(401, 'providencia', 'Auto del 19-05-2026.pdf', '2026-05-18 09:17', null, null, 'notifíquese por estado del 19-05-2026')],
            [1 => [401]],
        )->resultados[1];

        $this->assertNull($r->fecha);
        $this->assertSame(ResultadoFijacion::ORIGEN_POR_CONFIRMAR, $r->origen);
    }

    public function test_regla_fijacion_devuelve_resultados_por_actuacion(): void
    {
        $r = (new ReglaFijacion())->calcular($this->actuacionesEjemplo(), $this->publicacionesEjemplo());

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], array_keys($r));
        $this->assertSame('2026-05-19', $r[2]->fecha);
    }

    // --- Vinculador -------------------------------------------------------

    public function test_vinculador_una_actuacion_y_una_providencia_es_alta(): void
    {
        $calculo = (new CalculadoraFijacion())->calcular($this->actuacionesEjemplo(), $this->publicacionesEjemplo());

        $this->assertContains([5, 105, VinculadorPublicaciones::ALTA], $calculo->vinculos);
    }

    public function test_vinculador_empareja_camel_case_con_nombre(): void
    {
        $vinculos = (new VinculadorPublicaciones())->vincular(
            [
                $this->act(1, 'Auto Fija Fecha', '2026-05-06', '2026-05-10'),
                $this->act(2, 'Auto Ordena', '2026-05-06', '2026-05-10'),
            ],
            [
                $this->pub(501, 'estado', 'ESTADO 045_11-05-2026.pdf', '2026-05-10 12:45', '2026-05-11', '045'),
                $this->pub(502, 'providencia', 'AutoFijaFecha.pdf', '2026-05-10 12:45'),
                $this->pub(503, 'providencia', 'Providencia 2.pdf', '2026-05-10 12:45', null, null, 'Se ordena oficiar. AUTO ORDENA'),
            ],
            [1 => '2026-05-11', 2 => '2026-05-11'],
        );

        $this->assertEqualsCanonicalizing([
            [1, 502, VinculadorPublicaciones::ALTA],
            [2, 503, VinculadorPublicaciones::ALTA],
        ], $vinculos);
    }

    public function test_vinculador_sin_emparejamiento_unico_vincula_todas_por_revisar(): void
    {
        $calculo = (new CalculadoraFijacion())->calcular($this->actuacionesEjemplo(), $this->publicacionesEjemplo());

        // Dos "Auto Ordena" y dos providencias "AutoOrdena...": no hay emparejamiento único.
        foreach ([1, 2] as $act) {
            foreach ([102, 103] as $pub) {
                $this->assertContains([$act, $pub, VinculadorPublicaciones::POR_REVISAR], $calculo->vinculos);
            }
        }
        $this->assertCount(5, $calculo->vinculos);
    }

    public function test_vinculador_no_da_alta_si_la_providencia_la_reclaman_dos_actuaciones(): void
    {
        $vinculos = (new VinculadorPublicaciones())->vincular(
            [
                $this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16'),
                $this->act(2, 'Auto Ordena', '2026-04-08', '2026-05-16'),
            ],
            [
                $this->pub(601, 'estado', 'ESTADO 047_19-05-2026.pdf', '2026-05-18 09:17', '2026-05-19', '047'),
                $this->pub(602, 'providencia', 'AutoOrdena.pdf', '2026-05-18 09:17'),
                $this->pub(603, 'providencia', 'AutoRequiere.pdf', '2026-05-18 09:17'),
            ],
            [1 => '2026-05-19', 2 => '2026-05-19'],
        );

        $this->assertCount(4, $vinculos);
        foreach ($vinculos as $v) {
            $this->assertSame(VinculadorPublicaciones::POR_REVISAR, $v[2]);
        }
    }

    public function test_vinculo_de_actuacion_con_fecha_ambigua_es_por_revisar(): void
    {
        $calculo = (new CalculadoraFijacion())->calcular([
            $this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16'),
            $this->act(2, 'Fijacion Estado', '2026-05-17', '2026-05-16', '2026-05-17', '2026-05-17'),
            $this->act(3, 'Fijacion Estado', '2026-05-19', '2026-05-16', '2026-05-19', '2026-05-19'),
        ], [
            $this->pub(801, 'estado', 'ESTADO 046_17-05-2026.pdf', '2026-05-16 10:00', '2026-05-17', '046'),
            $this->pub(802, 'providencia', 'AutoOrdena.pdf', '2026-05-16 10:00'),
        ]);

        $this->assertTrue($calculo->resultados[1]->ambigua);
        $this->assertSame([[1, 802, VinculadorPublicaciones::POR_REVISAR]], $calculo->vinculos);
    }

    public function test_vinculador_omite_actuaciones_con_documento_cpnu(): void
    {
        $vinculos = (new VinculadorPublicaciones())->vincular(
            [$this->act(1, 'Auto Fija Fecha', '2026-05-06', '2026-05-10', null, null, true, true)],
            [
                $this->pub(501, 'estado', 'ESTADO 045_11-05-2026.pdf', '2026-05-10 12:45', '2026-05-11', '045'),
                $this->pub(502, 'providencia', 'AutoFijaFecha.pdf', '2026-05-10 12:45'),
            ],
            [1 => '2026-05-11'],
        );

        $this->assertSame([], $vinculos);
    }

    public function test_vinculador_ignora_actuaciones_sin_fecha_y_providencias_sin_estado(): void
    {
        $vinculos = (new VinculadorPublicaciones())->vincular(
            [$this->act(1, 'Auto Ordena', '2026-05-14', '2026-05-16')],
            [$this->pub(701, 'providencia', 'AutoOrdena.pdf', '2026-05-18 09:17')],
            [1 => null],
        );

        $this->assertSame([], $vinculos);
    }

    public function test_normaliza_camel_case_y_tildes(): void
    {
        $this->assertSame('auto fija fecha', VinculadorPublicaciones::normalizar('AutoFijaFecha'));
        $this->assertSame('fijacion en lista 5 dias', VinculadorPublicaciones::normalizar('Fijación En Lista (5) Días'));
    }
}
