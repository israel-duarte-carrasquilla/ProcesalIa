<?php

namespace Tests\Unit\Dominio\Estados;

use App\Dominio\Estados\EstadoLeido;
use App\Dominio\Estados\FilaEstado;
use App\Dominio\Estados\LectorEstadoJusticiaXxi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Los fixtures son SINTÉTICOS (nombres y radicados inventados) y copian la disposición exacta
 * del texto que produce smalot/pdfparser con un estado real de Justicia XXI: encabezado y pie
 * repetidos al inicio de cada página, páginas separadas por una línea vacía, cada celda en sus
 * propias líneas (radicado+clase, demandante, demandado, fecha+anotación), espacios finales y
 * un tabulador antes de la fecha cuando la celda del demandado está vacía.
 */
class LectorEstadoJusticiaXxiTest extends TestCase
{
    private const ESTADO_203 = 'Estado No. 203 De Jueves, 26 De Noviembre De 2026 ';

    private function fx(string $n): string
    {
        return file_get_contents(__DIR__."/../../../Fixtures/estados/{$n}.txt");
    }

    /** @return list<EstadoLeido> */
    private function leer(string $texto): array
    {
        return (new LectorEstadoJusticiaXxi)->leer($texto);
    }

    private function leerUno(string $texto): EstadoLeido
    {
        $estados = $this->leer($texto);
        $this->assertCount(1, $estados);

        return $estados[0];
    }

    /** Encabezado+pie de página tal como lo da pdfparser, con N registros declarados (null: sin la línea). */
    private function encabezado(?int $registros, string $lineaEstado = self::ESTADO_203, string $juzgado = 'Juzgado Municipal - Civil 004 Soledad '): string
    {
        return implode("\n", array_merge(
            ['REPUBLICA DE COLOMBIA - RAMA JUDICIAL DEL PODER ', 'PÚBLICO ', $juzgado, $lineaEstado],
            $registros === null ? [] : ["Número de Registros: {$registros} "],
            [
                'En la fecha jueves, 26 de noviembre de 2026, se fija el presente estado por el término legal, al iniciar la jornada legal establecida para el despacho judicial y se desfija en la misma fecha al terminar la ',
                'jornada laboral del despacho. ',
                'Generado de forma automática por Justicia XXI. ',
                'NOMBRE FICTICIO DE SECRETARIA ',
                'Secretaría ',
                'Código de Verificación ',
                '00000000-1111-2222-3333-444444444444 ',
                ' ',
                ' ',
                'FIJACION ESTADOS ',
                'Radicación Clase Demandante Demandado Fecha ',
                'Auto ',
                'Auto / Anotación ',
            ],
        ))."\n";
    }

    /** @param list<string> $filas */
    private function pagina(?int $registros, array $filas, string $lineaEstado = self::ESTADO_203): string
    {
        return $this->encabezado($registros, $lineaEstado).implode("\n", $filas);
    }

    /** @return list<array{string, ?string, string}> */
    private function filas(EstadoLeido $e): array
    {
        return array_map(fn (FilaEstado $f) => [$f->radicado23, $f->fechaAuto, $f->anotacion], $e->filas);
    }

    public function test_fixture_sintetico_da_las_filas_exactas_en_un_solo_estado(): void
    {
        $e = $this->leerUno($this->fx('estado_sintetico'));

        $this->assertSame('Juzgado De Circuito - Familia 009 Barranquilla', $e->juzgado);
        $this->assertSame('203', $e->numero);
        $this->assertSame('2026-11-26', $e->fecha);
        $this->assertSame(8, $e->registrosDeclarados);
        $this->assertFalse($e->incompleto);
        $this->assertSame([
            ['08001311000920260012300', '2026-11-25', 'AUTO NIEGA'],
            ['08001311000920260014500', '2026-11-25', 'AUTO LIBRA MANDAMIENTO EJECUTIVO PAGO'],
            ['08001311000920260020100', '2026-11-25', 'AUTO ORDENA'],
            ['08001311000920260033300', '2026-11-24', 'AUTO FIJA FECHA'],
            ['08001311000920260041200', '2026-11-25', 'AUTO RECHAZA'],
            ['08001311000920260047800', '2026-11-25', 'AUTO INADMITE AUTO NO AVOCA'],
            ['08001311000920190008800', '2026-11-25', 'AUTO ORDENA SEGUIR ADELANTE EJECUCION'],
            ['08001311000920260050200', '2026-11-25', 'AUTO INADMITE AUTO NO AVOCA'],
        ], $this->filas($e));
    }

    public function test_anotacion_partida_en_varias_lineas_se_une(): void
    {
        $e = $this->leerUno($this->pagina(1, [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            'Ana Ficticia ',
            'Pedro Inventado ',
            '25/11/2026 AUTO DECRETA ',
            'MEDIDAS ',
            'CAUTELARES  ',
            'Y ORDENA OFICIAR',
        ]));

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO DECRETA MEDIDAS CAUTELARES Y ORDENA OFICIAR']], $this->filas($e));
        $this->assertFalse($e->incompleto);
    }

    public function test_partes_en_tres_lineas_no_entran_en_la_anotacion(): void
    {
        $e = $this->leerUno($this->pagina(2, [
            '08001400300420260012300 Procesos ',
            'Verbales ',
            'Maria Del Carmen ',
            'Inventada ',
            'De La Prueba ',
            'Jose Ignacio ',
            'Ficticio ',
            'Ejemplar ',
            '25/11/2026 AUTO ADMITE ',
            '08001400300420260045600 Tutela Luis Ensayo ',
            'Modelo Pardo ',
            'Eps Imaginaria 24/11/2026 AUTO CONCEDE ',
            'IMPUGNACION',
        ]));

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO ADMITE'],
            ['08001400300420260045600', '2026-11-24', 'AUTO CONCEDE IMPUGNACION'],
        ], $this->filas($e));
    }

    public function test_encabezado_estado_no_203(): void
    {
        $e = $this->leerUno($this->encabezado(0));

        $this->assertSame('Juzgado Municipal - Civil 004 Soledad', $e->juzgado);
        $this->assertSame('203', $e->numero);
        $this->assertSame('2026-11-26', $e->fecha);
        $this->assertSame([], $e->filas);
        $this->assertSame(0, $e->registrosDeclarados);
        $this->assertFalse($e->incompleto);
    }

    /** @return array<string, array{string, string, string}> */
    public static function lineasDeEstado(): array
    {
        return [
            'mayúsculas' => ['Estado No. 7 De LUNES, 2 DE MARZO DE 2026', '7', '2026-03-02'],
            'minúsculas' => ['Estado No. 7 de miércoles, 9 de septiembre de 2026', '7', '2026-09-09'],
            'setiembre' => ['Estado No. 7 De Miercoles, 9 De Setiembre De 2026', '7', '2026-09-09'],
            'espaciado de pdftotext' => ['Estado No.        7      De    Sábado, 31 De Octubre De 2026', '7', '2026-10-31'],
            'Nro.' => ['Estado Nro. 12 De Lunes, 2 De Marzo De 2026', '12', '2026-03-02'],
            'N°' => ['Estado N° 12 De Lunes, 2 De Marzo De 2026', '12', '2026-03-02'],
            'No sin punto' => ['Estado No 12 De Lunes, 2 De Marzo De 2026', '12', '2026-03-02'],
            'sin día de la semana' => ['Estado No. 203 Del 26 De Noviembre De 2026', '203', '2026-11-26'],
        ];
    }

    #[DataProvider('lineasDeEstado')]
    public function test_variantes_del_encabezado_y_meses_en_espanol(string $linea, string $numero, string $fecha): void
    {
        $e = $this->leerUno($this->encabezado(0, $linea));

        $this->assertSame($numero, $e->numero);
        $this->assertSame($fecha, $e->fecha);
    }

    public function test_varios_estados_en_un_pdf_se_separan_con_sus_filas_y_registros(): void
    {
        $texto = implode("\n\n", [
            $this->pagina(2, ['08001400300420260012300 Tutela Ana Ficticia ', ' 	25/11/2026 AUTO ADMITE ']),
            $this->pagina(2, ['08001400300420260045600 Tutela Luis Ensayo ', ' 	25/11/2026 AUTO NIEGA']),
            $this->pagina(1, ['08001400300420260078900 Tutela Juan Ejemplo ', ' 	26/11/2026 AUTO ORDENA'], 'Estado No. 204 De Viernes, 27 De Noviembre De 2026 '),
            $this->pagina(1, ['08001400300420260011100 Tutela Rosa Modelo ', ' 	26/11/2026 AUTO REQUIERE'], 'Estado No. 204 De Viernes, 27 De Noviembre De 2026 '),
        ]);

        $estados = $this->leer($texto);

        $this->assertCount(2, $estados);
        [$a, $b] = $estados;
        $this->assertSame(['203', '2026-11-26', 2, false], [$a->numero, $a->fecha, $a->registrosDeclarados, $a->incompleto]);
        $this->assertSame(['08001400300420260012300', '08001400300420260045600'], array_column($this->filas($a), 0));
        $this->assertSame(['204', '2026-11-27', 1, true], [$b->numero, $b->fecha, $b->registrosDeclarados, $b->incompleto]);
        $this->assertSame(['08001400300420260078900', '08001400300420260011100'], array_column($this->filas($b), 0));
    }

    public function test_mismo_numero_con_otra_fecha_es_otro_estado(): void
    {
        $texto = $this->pagina(1, ['08001400300420260012300 Tutela Ana Ficticia ', ' 	25/11/2026 AUTO ADMITE'])."\n\n".
            $this->pagina(1, ['08001400300420260045600 Tutela Luis Ensayo ', ' 	26/11/2026 AUTO NIEGA'], 'Estado No. 203 De Viernes, 27 De Noviembre De 2026 ');

        $this->assertSame(['2026-11-26', '2026-11-27'], array_map(fn (EstadoLeido $e) => $e->fecha, $this->leer($texto)));
    }

    public function test_conteo_distinto_marca_incompleto(): void
    {
        $e = $this->leerUno($this->pagina(3, [
            '08001400300420260012300 Tutela Ana Ficticia ',
            'Eps Inventada 25/11/2026 AUTO ADMITE ',
            '08001400300420260045600 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA',
        ]));

        $this->assertCount(2, $e->filas);
        $this->assertSame(3, $e->registrosDeclarados);
        $this->assertTrue($e->incompleto);
    }

    public function test_sin_numero_de_registros_marca_incompleto(): void
    {
        $e = $this->leerUno($this->pagina(null, ['08001400300420260012300 Tutela Ana Ficticia ', ' 	25/11/2026 AUTO ADMITE']));

        $this->assertNull($e->registrosDeclarados);
        $this->assertCount(1, $e->filas);
        $this->assertTrue($e->incompleto);
    }

    public function test_solo_acepta_radicados_de_exactamente_23_digitos(): void
    {
        $e = $this->leerUno($this->pagina(1, [
            '0800140030042026001230 Tutela Ana Ficticia ',
            ' 	25/11/2026 AUTO ADMITE ',
            '080014003004202600123001 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA ',
            '08001400300420260045600 Tutela Juan Ejemplo ',
            ' 	25/11/2026 AUTO ORDENA',
        ]));

        $this->assertSame([['08001400300420260045600', '2026-11-25', 'AUTO ORDENA']], $this->filas($e));
    }

    public function test_radicado_pegado_a_la_clase_se_acepta(): void
    {
        $e = $this->leerUno($this->pagina(1, ['08001400300420260012300Tutela Ana Ficticia ', ' 	25/11/2026 AUTO ADMITE']));

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ADMITE']], $this->filas($e));
    }

    public function test_radicado_con_guiones_o_puntos_se_normaliza(): void
    {
        $e = $this->leerUno($this->pagina(2, [
            '08001-40-03-004-2026-00123-00 Tutela Ana Ficticia ',
            ' 	25/11/2026 AUTO ADMITE ',
            '08001.40.03.004.2026.00456.00 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA',
        ]));

        $this->assertSame(['08001400300420260012300', '08001400300420260045600'], array_column($this->filas($e), 0));
    }

    public function test_clase_en_la_linea_siguiente_al_radicado_abre_fila(): void
    {
        $e = $this->leerUno($this->pagina(1, ['08001400300420260012300 ', 'Tutela ', 'Ana Ficticia ', ' 	25/11/2026 AUTO ADMITE']));

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ADMITE']], $this->filas($e));
    }

    public function test_radicado_citado_dentro_de_la_anotacion_no_abre_fila(): void
    {
        $e = $this->leerUno($this->pagina(1, [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            'Ana Ficticia ',
            ' 	25/11/2026 AUTO ORDENA ACUMULAR AL PROCESO 08001400300420250099900',
        ]));

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ORDENA ACUMULAR AL PROCESO 08001400300420250099900']], $this->filas($e));
    }

    public function test_anotacion_que_salta_a_una_linea_que_empieza_con_radicado_no_abre_fila(): void
    {
        $e = $this->leerUno($this->pagina(2, [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            'Ana Ficticia ',
            ' 	25/11/2026 AUTO ORDENA ACUMULAR ',
            '08001400300420250099900 AL PROCESO ',
            'DE LA REFERENCIA ',
            '08001400300420260045600 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA',
        ]));

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO ORDENA ACUMULAR 08001400300420250099900 AL PROCESO DE LA REFERENCIA'],
            ['08001400300420260045600', '2026-11-25', 'AUTO NIEGA'],
        ], $this->filas($e));
        $this->assertFalse($e->incompleto);
    }

    public function test_anotacion_que_salta_a_radicado_con_fecha_en_esa_linea_no_abre_fila(): void
    {
        $e = $this->leerUno($this->pagina(1, [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            'Ana Ficticia ',
            ' 	25/11/2026 AUTO ORDENA ACUMULAR ',
            '08001400300420250099900 AL PROCESO RADICADO EL 02/02/2025',
        ]));

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO ORDENA ACUMULAR 08001400300420250099900 AL PROCESO RADICADO EL 02/02/2025'],
        ], $this->filas($e));
        $this->assertFalse($e->incompleto);
    }

    public function test_linea_de_partes_que_empieza_con_23_digitos_no_abre_fila(): void
    {
        $e = $this->leerUno($this->pagina(2, [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            '08001400300420260099900 Fiduciaria ',
            'Ejemplo S.a. ',
            'Pedro Inventado ',
            '25/11/2026 AUTO LIBRA ',
            'MANDAMIENTO ',
            '08001400300420260045600 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA',
        ]));

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO LIBRA MANDAMIENTO'],
            ['08001400300420260045600', '2026-11-25', 'AUTO NIEGA'],
        ], $this->filas($e));
    }

    public function test_fecha_auto_es_la_que_abre_la_anotacion_no_una_fecha_en_las_partes(): void
    {
        $e = $this->leerUno($this->pagina(1, [
            '08001400300420260012300 Procesos De ',
            'Sucesion ',
            'Sucesion De Juan Ficticio Fallecido El 01/02/2020 ',
            ' 	25/11/2026 AUTO ADMITE',
        ]));

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ADMITE']], $this->filas($e));
    }

    public function test_fecha_auto_imposible_no_se_acepta(): void
    {
        $e = $this->leerUno($this->pagina(1, ['08001400300420260012300 Tutela Ana Ficticia ', ' 	31/11/2026 AUTO ADMITE']));

        $this->assertNull($e->filas[0]->fechaAuto);
        $this->assertTrue($e->incompleto);
    }

    public function test_fila_sin_fecha_de_auto_se_conserva_y_marca_incompleto(): void
    {
        $e = $this->leerUno($this->pagina(1, ['08001400300420260012300 Tutela Ana Ficticia ', 'Eps Inventada']));

        $this->assertCount(1, $e->filas);
        $this->assertSame('08001400300420260012300', $e->filas[0]->radicado23);
        $this->assertNull($e->filas[0]->fechaAuto);
        $this->assertSame('', $e->filas[0]->anotacion);
        $this->assertTrue($e->incompleto);
    }

    public function test_salto_de_pagina_antes_de_la_fecha(): void
    {
        $texto = $this->pagina(2, ['08001400300420260012300 Procesos ', 'Verbales ', 'Ana Ficticia '])."\n\n".
            $this->pagina(2, [
                'Pedro Inventado ',
                '25/11/2026 AUTO ADMITE ',
                '08001400300420260045600 Tutela Luis Ensayo ',
                ' 	25/11/2026 AUTO NIEGA',
            ]);

        $e = $this->leerUno($texto);

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO ADMITE'],
            ['08001400300420260045600', '2026-11-25', 'AUTO NIEGA'],
        ], $this->filas($e));
        $this->assertFalse($e->incompleto);
    }

    public function test_anotacion_cortada_por_salto_de_pagina_se_une_sin_encabezado_ni_titulos(): void
    {
        $texto = $this->pagina(2, ['08001400300420260012300 Procesos ', 'Ejecutivos ', 'Ana Ficticia ', '25/11/2026 AUTO DECRETA ', 'MEDIDAS '])."\n\n".
            $this->pagina(2, [
                'CAUTELARES ',
                '08001400300420260045600 Tutela Luis Ensayo ',
                ' 	25/11/2026 AUTO NIEGA',
            ]);

        $e = $this->leerUno($texto);

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO DECRETA MEDIDAS CAUTELARES'],
            ['08001400300420260045600', '2026-11-25', 'AUTO NIEGA'],
        ], $this->filas($e));
    }

    public function test_linea_en_blanco_dentro_de_la_anotacion_no_la_corta(): void
    {
        $e = $this->leerUno($this->pagina(1, [
            '08001400300420260012300 Tutela Ana Ficticia ',
            ' 	25/11/2026 AUTO ORDENA ',
            ' ',
            'NOTIFICAR',
        ]));

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ORDENA NOTIFICAR']], $this->filas($e));
    }

    /** @return array<string, array{list<string>}> */
    public static function pies(): array
    {
        return [
            'número de registros' => [['Número de Registros: 1']],
            'frase de cierre' => [['En la fecha jueves, 26 de noviembre de 2026, se fija el presente estado por el término legal']],
            'generado por Justicia XXI' => [['Generado de forma automática por Justicia XXI.']],
            'código de verificación' => [['Código de Verificación']],
        ];
    }

    /** @param list<string> $pie */
    #[DataProvider('pies')]
    public function test_tras_el_pie_o_la_frase_de_cierre_no_se_agregan_lineas(array $pie): void
    {
        // Disposición con el pie al final (como pdftotext): nada tras él entra en la anotación.
        $texto = implode("\n", array_merge([
            'REPUBLICA DE COLOMBIA - RAMA JUDICIAL DEL PODER PÚBLICO',
            'Juzgado Municipal - Civil 004 Soledad',
            'Estado No. 203 De Jueves, 26 De Noviembre De 2026',
            'FIJACION ESTADOS',
            '08001400300420260012300 Tutela Ana Ficticia ',
            ' 	25/11/2026 AUTO ORDENA',
            '',
        ], $pie, ['NOMBRE FICTICIO DE SECRETARIA', 'NOTA SIN RELACION']));

        $e = $this->leerUno($texto);

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ORDENA']], $this->filas($e));
    }

    public function test_publico_no_se_toma_como_juzgado(): void
    {
        $texto = $this->encabezado(0, self::ESTADO_203, '');

        $this->assertSame([], $this->leer($texto));
    }

    /** @return array<string, array{string}> */
    public static function textosAjenos(): array
    {
        return [
            'vacío' => [''],
            'otro documento' => ["JUZGADO PRIMERO CIVIL\nAUTO INTERLOCUTORIO No. 45\nBarranquilla, 26 de noviembre de 2026\n08001400300420260012300"],
            'estado de otro sistema (sin FIJACION ESTADOS)' => ["Juzgado De Circuito - Familia 009 Barranquilla\nEstado No. 203 De Jueves, 26 De Noviembre De 2026\n08001400300420260012300 Tutela 25/11/2026 AUTO"],
        ];
    }

    #[DataProvider('textosAjenos')]
    public function test_texto_que_no_es_justicia_xxi_da_lista_vacia(string $texto): void
    {
        $this->assertSame([], $this->leer($texto));
    }

    public function test_sin_fecha_reconocible_da_lista_vacia(): void
    {
        $this->assertSame([], $this->leer($this->encabezado(0, 'Estado No. 203 De Jueves, 26 De Brumario De 2026 ')));
        $this->assertSame([], $this->leer($this->encabezado(0, 'Estado No. 203 De Jueves, 31 De Noviembre De 2026 ')));
        $this->assertSame([], $this->leer($this->encabezado(0, 'Estado No. 203 ')));
    }
}
