<?php

namespace Tests\Unit\Dominio\Despachos;

use App\Dominio\Despachos\PrefijoEstado;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Títulos sintéticos con la forma de los estados del portal. */
class PrefijoEstadoTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function titulos(): array
    {
        $fam9 = 'juzgado de circuito - familia 009 barranquilla';

        return [
            'básico con (n).pdf' => ["{$fam9}_26-11-2026 (1).pdf", $fam9, '2026-11-26'],
            'sin (n)' => ["{$fam9}_26-11-2026.pdf", $fam9, '2026-11-26'],
            'sin extensión' => ["{$fam9}_26-11-2026", $fam9, '2026-11-26'],
            'PDF en mayúsculas y (12)' => ["{$fam9}_26-11-2026 (12).PDF", $fam9, '2026-11-26'],
            'estado NNN' => ['estado 065 juzgado de circuito - familia 001 barranquilla_25-11-2026 (1).pdf', 'juzgado de circuito - familia 001 barranquilla', '2026-11-25'],
            'ESTADO en mayúsculas' => ['ESTADO 047 juzgado de circuito - familia 001 barranquilla_19-05-2026.pdf', 'juzgado de circuito - familia 001 barranquilla', '2026-05-19'],
            'estadoNNN pegado' => ['estado065 juzgado de circuito - familia 001 barranquilla_25-11-2026 (2).pdf', 'juzgado de circuito - familia 001 barranquilla', '2026-11-25'],
            'estado No. NNN' => ['Estado No. 203 juzgado municipal - civil 004 soledad_02-12-2026 (1).pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'mayúsculas a minúsculas, conserva espaciado y guiones' => ['  JUZGADO DE CIRCUITO  -  LABORAL 002 SANTA MARTA_01-12-2026 (1).pdf ', 'juzgado de circuito  -  laboral 002 santa marta', '2026-12-01'],
            'tribunal con De <día>, DD De <mes> De AAAA' => ['Estado No. 96 De Martes, 16 De Junio De 2026 tribunal superior sala civil-familia_16-06-2026.pdf', 'tribunal superior sala civil-familia', '2026-06-16'],
            'De <día> sin coma, miércoles con tilde' => ['estado 7 de miércoles 3 de diciembre de 2026 tribunal superior sala laboral_03-12-2026 (1).pdf', 'tribunal superior sala laboral', '2026-12-03'],
            'Estado Nro.' => ['Estado Nro. 12 juzgado municipal - civil 004 soledad_02-12-2026.pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'estado n°' => ['estado n° 12 juzgado municipal - civil 004 soledad_02-12-2026.pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'Estado Nº' => ['Estado Nº 12 juzgado municipal - civil 004 soledad_02-12-2026.pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'ESTADOS 12' => ['ESTADOS 12 juzgado municipal - civil 004 soledad_02-12-2026.pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'estado electrónico 12' => ['estado electrónico 12 juzgado municipal - civil 004 soledad_02-12-2026.pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'guion tras la etiqueta' => ['estado 12 - juzgado municipal - civil 004 soledad_02-12-2026.pdf', 'juzgado municipal - civil 004 soledad', '2026-12-02'],
            'tildes y eñe' => ['JUZGADO MUNICIPAL - PEQUEÑAS CAUSAS 001 CIÉNAGA_03-12-2026.pdf', 'juzgado municipal - pequeñas causas 001 ciénaga', '2026-12-03'],
        ];
    }

    #[DataProvider('titulos')]
    public function test_extrae_prefijo_y_fecha(string $titulo, string $prefijo, string $fecha): void
    {
        $this->assertSame(['prefijo' => $prefijo, 'fecha' => $fecha], PrefijoEstado::deTitulo($titulo));
    }

    /** @return array<string, array{0: string}> */
    public static function noSonEstados(): array
    {
        return [
            'sin fecha' => ['juzgado de circuito - familia 009 barranquilla (1).pdf'],
            'fecha sin guion bajo' => ['juzgado de circuito - familia 009 barranquilla 26-11-2026.pdf'],
            'fecha en medio' => ['juzgado_26-11-2026 auto que admite.pdf'],
            'fecha imposible' => ['juzgado de circuito - familia 009 barranquilla_31-02-2026.pdf'],
            'solo fecha' => ['_26-11-2026.pdf'],
            'solo estado y fecha' => ['estado 065 _26-11-2026.pdf'],
            'vacío' => [''],
            'providencia' => ['AUTO ADMITE DEMANDA 2024-00123.pdf'],
            'traslado con fecha final' => ['traslado juzgado municipal - civil 004 soledad_02-12-2026.pdf'],
            'auto con fecha final' => ['Auto 2024-00123 juzgado municipal - civil 004 soledad_02-12-2026.pdf'],
            'fijación en lista' => ['fijacion en lista juzgado municipal - civil 004 soledad_02-12-2026.pdf'],
            'solo etiqueta y fecha larga' => ['Estado No. 96 De Martes, 16 De Junio De 2026_16-06-2026.pdf'],
        ];
    }

    #[DataProvider('noSonEstados')]
    public function test_devuelve_null_sin_fecha_final(string $titulo): void
    {
        $this->assertNull(PrefijoEstado::deTitulo($titulo));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function etiquetas(): array
    {
        return [
            'estado NNN' => ['estado 065 juzgado x_26-11-2026.pdf', true],
            'estadoNNN' => ['estado065 juzgado x_26-11-2026.pdf', true],
            'Estado No.' => ['Estado No. 96 De Martes, 16 De Junio De 2026 tribunal_16-06-2026.pdf', true],
            'ESTADOS' => ['ESTADOS 12 juzgado x_26-11-2026.pdf', true],
            'estado electrónico' => ['estado electrónico 12 juzgado x', true],
            'sin etiqueta' => ['juzgado de circuito - familia 009 barranquilla_26-11-2026.pdf', false],
            'traslado' => ['traslado juzgado x_26-11-2026.pdf', false],
            'estado sin número' => ['estado de cuenta juzgado x_26-11-2026.pdf', false],
        ];
    }

    #[DataProvider('etiquetas')]
    public function test_reconoce_la_etiqueta_de_estado_al_inicio(string $titulo, bool $esperado): void
    {
        $this->assertSame($esperado, PrefijoEstado::empiezaConEtiqueta($titulo));
    }

    public function test_consulta_exacta_entre_comillas(): void
    {
        $this->assertSame(
            '"juzgado de circuito - familia 009 barranquilla_06-01-2027"',
            PrefijoEstado::consulta('juzgado de circuito - familia 009 barranquilla', new DateTimeImmutable('2027-01-06')),
        );
    }
}
