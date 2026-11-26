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
    private function fx(string $n): string
    {
        return file_get_contents(__DIR__."/../../../Fixtures/estados/{$n}.txt");
    }

    private function leer(string $texto): ?EstadoLeido
    {
        return (new LectorEstadoJusticiaXxi)->leer($texto);
    }

    /** Encabezado de página tal como lo da pdfparser, con N registros declarados. */
    private function encabezado(int $registros, string $lineaEstado = 'Estado No. 203 De Jueves, 26 De Noviembre De 2026 '): string
    {
        return implode("\n", [
            'REPUBLICA DE COLOMBIA - RAMA JUDICIAL DEL PODER ',
            'PÚBLICO ',
            'Juzgado Municipal - Civil 004 Soledad ',
            $lineaEstado,
            "Número de Registros: {$registros} ",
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
        ])."\n";
    }

    /** @return list<array{string, string, string}> */
    private function filas(EstadoLeido $e): array
    {
        return array_map(fn (FilaEstado $f) => [$f->radicado23, $f->fechaAuto, $f->anotacion], $e->filas);
    }

    public function test_fixture_sintetico_da_las_filas_exactas(): void
    {
        $e = $this->leer($this->fx('estado_sintetico'));

        $this->assertNotNull($e);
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
        $texto = $this->encabezado(1).implode("\n", [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            'Ana Ficticia ',
            'Pedro Inventado ',
            '25/11/2026 AUTO DECRETA ',
            'MEDIDAS ',
            'CAUTELARES  ',
            'Y ORDENA OFICIAR',
        ]);

        $e = $this->leer($texto);

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO DECRETA MEDIDAS CAUTELARES Y ORDENA OFICIAR']], $this->filas($e));
        $this->assertFalse($e->incompleto);
    }

    public function test_partes_en_tres_lineas_no_entran_en_la_anotacion(): void
    {
        $texto = $this->encabezado(2).implode("\n", [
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
        ]);

        $e = $this->leer($texto);

        $this->assertSame([
            ['08001400300420260012300', '2026-11-25', 'AUTO ADMITE'],
            ['08001400300420260045600', '2026-11-24', 'AUTO CONCEDE IMPUGNACION'],
        ], $this->filas($e));
    }

    public function test_encabezado_estado_no_203(): void
    {
        $e = $this->leer($this->encabezado(0).'');

        $this->assertNotNull($e);
        $this->assertSame('Juzgado Municipal - Civil 004 Soledad', $e->juzgado);
        $this->assertSame('203', $e->numero);
        $this->assertSame('2026-11-26', $e->fecha);
        $this->assertSame([], $e->filas);
        $this->assertSame(0, $e->registrosDeclarados);
        $this->assertFalse($e->incompleto);
    }

    /** @return array<string, array{string, string}> */
    public static function lineasDeFecha(): array
    {
        return [
            'mayúsculas' => ['Estado No. 7 De LUNES, 2 DE MARZO DE 2026', '2026-03-02'],
            'minúsculas' => ['Estado No. 7 de miércoles, 9 de septiembre de 2026', '2026-09-09'],
            'setiembre' => ['Estado No. 7 De Miercoles, 9 De Setiembre De 2026', '2026-09-09'],
            'espaciado de pdftotext' => ['Estado No.        7      De    Sábado, 31 De Octubre De 2026', '2026-10-31'],
        ];
    }

    #[DataProvider('lineasDeFecha')]
    public function test_fecha_con_meses_en_espanol_sin_importar_mayusculas_ni_tildes(string $linea, string $esperada): void
    {
        $e = $this->leer($this->encabezado(0, $linea));

        $this->assertSame($esperada, $e?->fecha);
        $this->assertSame('7', $e->numero);
    }

    public function test_conteo_distinto_marca_incompleto(): void
    {
        $texto = $this->encabezado(3).implode("\n", [
            '08001400300420260012300 Tutela Ana Ficticia ',
            'Eps Inventada 25/11/2026 AUTO ADMITE ',
            '08001400300420260045600 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA',
        ]);

        $e = $this->leer($texto);

        $this->assertCount(2, $e->filas);
        $this->assertSame(3, $e->registrosDeclarados);
        $this->assertTrue($e->incompleto);
    }

    public function test_sin_numero_de_registros_no_es_incompleto_por_conteo(): void
    {
        $texto = str_replace("Número de Registros: 1 \n", '', $this->encabezado(1)).
            "08001400300420260012300 Tutela Ana Ficticia \n 	25/11/2026 AUTO ADMITE";

        $e = $this->leer($texto);

        $this->assertNull($e->registrosDeclarados);
        $this->assertCount(1, $e->filas);
        $this->assertFalse($e->incompleto);
    }

    public function test_solo_acepta_radicados_de_exactamente_23_digitos(): void
    {
        $texto = $this->encabezado(1).implode("\n", [
            '0800140030042026001230 Tutela Ana Ficticia ',
            ' 	25/11/2026 AUTO ADMITE ',
            '080014003004202600123001 Tutela Luis Ensayo ',
            ' 	25/11/2026 AUTO NIEGA ',
            '08001400300420260045600 Tutela Juan Ejemplo ',
            ' 	25/11/2026 AUTO ORDENA',
        ]);

        $e = $this->leer($texto);

        $this->assertSame([['08001400300420260045600', '2026-11-25', 'AUTO ORDENA']], $this->filas($e));
    }

    public function test_radicado_citado_dentro_de_la_anotacion_no_abre_fila(): void
    {
        $texto = $this->encabezado(1).implode("\n", [
            '08001400300420260012300 Procesos ',
            'Ejecutivos ',
            'Ana Ficticia ',
            ' 	25/11/2026 AUTO ORDENA ACUMULAR AL ',
            'PROCESO 08001400300420250099900',
        ]);

        $e = $this->leer($texto);

        $this->assertSame([['08001400300420260012300', '2026-11-25', 'AUTO ORDENA ACUMULAR AL PROCESO 08001400300420250099900']], $this->filas($e));
    }

    public function test_fila_sin_fecha_de_auto_se_conserva_y_marca_incompleto(): void
    {
        $texto = $this->encabezado(1)."08001400300420260012300 Tutela Ana Ficticia \nEps Inventada";

        $e = $this->leer($texto);

        $this->assertCount(1, $e->filas);
        $this->assertSame('08001400300420260012300', $e->filas[0]->radicado23);
        $this->assertNull($e->filas[0]->fechaAuto);
        $this->assertSame('', $e->filas[0]->anotacion);
        $this->assertTrue($e->incompleto);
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
    public function test_texto_que_no_es_justicia_xxi_da_null(string $texto): void
    {
        $this->assertNull($this->leer($texto));
    }

    public function test_sin_fecha_reconocible_da_null(): void
    {
        $this->assertNull($this->leer($this->encabezado(0, 'Estado No. 203 De Jueves, 26 De Brumario De 2026 ')));
        $this->assertNull($this->leer($this->encabezado(0, 'Estado No. 203 De Jueves, 31 De Noviembre De 2026 ')));
        $this->assertNull($this->leer($this->encabezado(0, 'Estado No. 203 ')));
    }
}
