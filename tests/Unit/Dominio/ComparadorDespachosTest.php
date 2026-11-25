<?php

namespace Tests\Unit\Dominio;

use App\Dominio\Despachos\ComparadorDespachos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComparadorDespachosTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function coinciden(): array
    {
        return [
            'ordinal y oralidad' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE ORALIDAD DE MEDELLÍN'],
            'palabras en otro orden' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'Medellín, Juzgado Civil del Circuito Primero'],
            'número sin ceros' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'Juzgado 1 Civil del Circuito de Medellín. Rad. 05001-31-03-001-2024-00001-00'],
            'ordinal compuesto' => ['JUZGADO 011 CIVIL MUNICIPAL DE BOGOTA', 'JUZGADO DECIMO PRIMERO CIVIL MUNICIPAL DE BOGOTÁ D.C.'],
            'ordinal en una palabra' => ['JUZGADO 012 DE FAMILIA DE CALI', 'Juzgado Duodécimo de Familia de Cali'],
            'cardinal once' => ['JUZGADO 011 LABORAL DEL CIRCUITO DE BOGOTA', 'JUZGADO ONCE LABORAL DEL CIRCUITO DE BOGOTA'],
            'vigésimo' => ['JUZGADO 023 CIVIL MUNICIPAL DE MEDELLIN', 'JUZGADO VIGÉSIMO TERCERO CIVIL MUNICIPAL DE MEDELLÍN'],
            'tribunal sin número' => ['TRIBUNAL SUPERIOR DE MEDELLIN SALA CIVIL', 'Tribunal Superior del Distrito Judicial de Medellín - Sala Civil'],
            'título de estado' => ['JUZGADO 001 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA', 'ESTADO 047 juzgado de circuito - familia 001 barranquilla_19-05-2026.pdf'],
            'segundo masculino' => ['JUZGADO 2 DE FAMILIA DE CALI', 'JUZGADO SEGUNDO DE FAMILIA DE CALI'],
            'plurales' => ['JUZGADO 002 DE PEQUEÑAS CAUSAS Y COMPETENCIA MULTIPLE DE ENVIGADO', 'JUZGADO SEGUNDO DE PEQUEÑAS CAUSAS Y COMPETENCIAS MÚLTIPLES DE ENVIGADO'],
            'pequeñas causas' => ['JUZGADO 002 DE PEQUEÑAS CAUSAS Y COMPETENCIA MULTIPLE DE ENVIGADO', 'Juzgado Segundo de Pequeñas Causas y Competencia Múltiple de Envigado'],
        ];
    }

    #[DataProvider('coinciden')]
    public function test_coincide(string $cpnu, string $texto): void
    {
        $this->assertTrue(ComparadorDespachos::coincide($cpnu, $texto));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function noCoinciden(): array
    {
        return [
            'municipal contra circuito' => ['JUZGADO 001 CIVIL MUNICIPAL DE MEDELLIN', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE MEDELLIN'],
            '1 contra 11' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO 11 CIVIL DEL CIRCUITO DE MEDELLIN'],
            '1 contra décimo primero' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO DECIMO PRIMERO CIVIL DEL CIRCUITO DE MEDELLIN'],
            '11 contra 1' => ['JUZGADO 011 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE MEDELLIN'],
            'otra ciudad' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE BELLO'],
            'otra especialidad' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO PRIMERO LABORAL DEL CIRCUITO DE MEDELLIN'],
            'número del radicado no cuenta' => ['JUZGADO 011 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO CIVIL DEL CIRCUITO DE MEDELLIN 2024-00011-00'],
            'otro juzgado y PRIMERO de la parte resolutiva' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO CUARTO CIVIL DEL CIRCUITO DE MEDELLIN RESUELVE PRIMERO ADMITIR'],
            'palabras dispersas' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'Juzgado Primero de Familia de Bello remite al tribunal civil del circuito de Medellín'],
            'tribunal de otra sala' => ['TRIBUNAL SUPERIOR DE MEDELLIN SALA CIVIL', 'Tribunal Superior de Medellín Sala Laboral'],
            'circuito con apelación del municipal' => ['JUZGADO 001 CIVIL MUNICIPAL DE MEDELLIN', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE MEDELLIN conoce la apelación del juzgado municipal'],
            'municipal con mención del circuito' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'JUZGADO PRIMERO CIVIL MUNICIPAL DE MEDELLIN remite al juzgado del circuito'],
            'pequeñas causas no es municipal' => ['JUZGADO 001 CIVIL MUNICIPAL DE MEDELLIN', 'JUZGADO PRIMERO DE PEQUEÑAS CAUSAS CIVIL DE MEDELLIN'],
            'dos juzgados seguidos' => ['JUZGADO 001 CIVIL MUNICIPAL DE BELLO', 'JUZGADO PRIMERO CIVIL MUNICIPAL DE MEDELLIN y JUZGADO CIVIL MUNICIPAL DE BELLO'],
            'segunda instancia no es número' => ['JUZGADO 2 DE FAMILIA DE CALI', 'JUZGADO DE FAMILIA DE CALI SEGUNDA instancia'],
            'pequeñas causas contra civil municipal' => ['JUZGADO 001 DE PEQUEÑAS CAUSAS CIVIL DE MEDELLIN', 'JUZGADO PRIMERO CIVIL MUNICIPAL DE MEDELLIN PEQUEÑAS CAUSAS'],
            'texto vacío' => ['JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', ''],
            'nombre vacío' => ['', 'JUZGADO PRIMERO CIVIL'],
        ];
    }

    #[DataProvider('noCoinciden')]
    public function test_no_coincide(string $cpnu, string $texto): void
    {
        $this->assertFalse(ComparadorDespachos::coincide($cpnu, $texto));
    }

    public function test_tokens_significativos(): void
    {
        $this->assertSame(['JUZGADO', '1', 'CIVIL', 'CIRCUITO', 'MEDELLIN'], ComparadorDespachos::tokens('Juzgado 001 Civil del Circuito de Oralidad de Medellín'));
        $this->assertSame(['JUZGADO', '11', 'CIVIL', 'MUNICIPAL'], ComparadorDespachos::tokens('JUZGADO DÉCIMO PRIMERO CIVIL MUNICIPAL'));
        $this->assertSame(['JUZGADO', '30', 'PENAL'], ComparadorDespachos::tokens('JUZGADO TRIGÉSIMO PENAL'));
        $this->assertSame(['JUZGADO', '21', 'PENAL'], ComparadorDespachos::tokens('JUZGADO VEINTIUNO PENAL'));
        $this->assertSame(['SALA', 'SEGUNDA', 'PEQUENA', 'CAUSA'], ComparadorDespachos::tokens('Sala Segunda Pequeñas Causas'));
    }

    public function test_normalizar(): void
    {
        $this->assertSame('JUZGADO PRIMERO DE MEDELLIN', ComparadorDespachos::normalizar("  juzgado  primero\tde Medellín "));
    }
}
