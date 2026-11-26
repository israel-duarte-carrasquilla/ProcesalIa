<?php

namespace Tests\Unit\Dominio;

use App\Dominio\Identificacion\IdentificacionInvalida;
use App\Dominio\Identificacion\NumeroIdentificacion;
use App\Enums\TipoIdentificacion as T;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NumeroIdentificacionTest extends TestCase
{
    public static function validos(): array
    {
        $nbsp = "\u{00A0}";

        return [
            'NIT con puntos y DV' => [T::NIT, '800.197.268-4', '800197268-4'],
            'NIT con DV' => [T::NIT, '900123456-8', '900123456-8'],
            'NIT con puntos, espacios y DV' => [T::NIT, ' 900.123.456 -8', '900123456-8'],
            'NIT base de 8 dígitos' => [T::NIT, '12345678-8', '12345678-8'],
            'NIT base de 10 dígitos' => [T::NIT, '9001234567-0', '9001234567-0'],
            'NIT con espacios alrededor e internos' => [T::NIT, ' 900 123 456 - 8 ', '900123456-8'],
            'NIT con espacio duro' => [T::NIT, $nbsp.'900123456'.$nbsp.'-8'.$nbsp, '900123456-8'],
            'CC con puntos' => [T::CC, '1.020.304.050', '1020304050'],
            'CC 5 dígitos' => [T::CC, '12345', '12345'],
            'CC con espacios' => [T::CC, ' 1 020 304 ', '1020304'],
            'CE alfanumérica' => [T::CE, 'AB123', 'AB123'],
            'CE en mayúsculas' => [T::CE, 'ab123', 'AB123'],
            'CE 15' => [T::CE, str_repeat('A1', 7).'B', 'A1A1A1A1A1A1A1B'],
            'Pasaporte' => [T::PA, 'AX-12345', 'AX-12345'],
            'Pasaporte en mayúsculas' => [T::PA, 'ax-12345', 'AX-12345'],
            'Pasaporte con espacio' => [T::PA, 'AB 123', 'AB123'],
            'NIT extranjero en mayúsculas' => [T::NIT_EXT, 'de-3456789', 'DE-3456789'],
        ];
    }

    #[DataProvider('validos')]
    public function test_normaliza(T $tipo, string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, NumeroIdentificacion::normalizar($tipo, $entrada));
    }

    public static function invalidos(): array
    {
        return [
            'NIT 8 dígitos sin guion' => [T::NIT, '90012345'],
            'NIT 12 dígitos sin guion' => [T::NIT, '900123456789'],
            'NIT sin guion aunque el último dígito cuadre' => [T::NIT, '9001234568'],
            'NIT sin guion con puntos' => [T::NIT, '9.001.234.568'],
            'NIT sin guion 900123455' => [T::NIT, '900123455'],
            'NIT base de 7 dígitos' => [T::NIT, '1234567-1'],
            'NIT base de 11 dígitos' => [T::NIT, '90012345678-1'],
            'NIT sin DV que no cuadra' => [T::NIT, '9001234567'],
            'NIT con puntos sin DV' => [T::NIT, '900.123.456'],
            'NIT con letras' => [T::NIT, '90012345A-1'],
            'NIT DV de dos dígitos' => [T::NIT, '900123456-78'],
            'NIT DV incorrecto' => [T::NIT, '900.123.456-7'],
            'NIT vacío' => [T::NIT, ''],
            'NIT puntos dobles' => [T::NIT, '..900..'],
            'NIT puntos en los extremos' => [T::NIT, '.12345.'],
            'NIT puntos mal agrupados' => [T::NIT, '9001.23456-8'],
            'NIT solo ceros' => [T::NIT, '000000000-0'],
            'CC 4 dígitos' => [T::CC, '1234'],
            'CC 11 dígitos' => [T::CC, '12345678901'],
            'CC con guion' => [T::CC, '12345-6'],
            'CC puntos mal agrupados' => [T::CC, '1020.304.050'],
            'CC puntos en los extremos' => [T::CC, '.12345.'],
            'CC solo ceros' => [T::CC, '00000'],
            'CE 2' => [T::CE, 'A1'],
            'CE 16' => [T::CE, str_repeat('A', 16)],
            'CE con guion' => [T::CE, 'AB-123'],
            'CE solo ceros' => [T::CE, '000'],
            'PA 2' => [T::PA, 'A1'],
            'PA 21' => [T::PA, str_repeat('A', 21)],
            'PA con punto' => [T::PA, 'AB.123'],
            'PA solo ceros y guiones' => [T::PA, '00-00'],
            'NITE con punto' => [T::NIT_EXT, '12.345'],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_rechaza(T $tipo, string $entrada): void
    {
        $this->expectException(IdentificacionInvalida::class);
        NumeroIdentificacion::normalizar($tipo, $entrada);
    }

    public static function nitsSinGuion(): array
    {
        return [['900123455'], ['9001234568'], ['9001234567'], ['900.123.456'], ['90012345670'], ['12345'], ['900123456789']];
    }

    #[DataProvider('nitsSinGuion')]
    public function test_mensaje_de_nit_sin_guion(string $nit): void
    {
        try {
            NumeroIdentificacion::normalizar(T::NIT, $nit);
            $this->fail("Debía rechazar {$nit}.");
        } catch (IdentificacionInvalida $e) {
            $this->assertSame(NumeroIdentificacion::MENSAJE_NIT_SIN_GUION, $e->getMessage());
            $this->assertSame('Escribe el NIT con su dígito de verificación separado por guion, por ejemplo 900123456-8.', $e->getMessage());
        }
    }

    public function test_ningun_nit_sin_guion_se_acepta(): void
    {
        mt_srand(20261126);
        for ($i = 0; $i < 2000; $i++) {
            $nit = (string) mt_rand(1, 9);
            for ($n = mt_rand(9, 11) - 1; $n > 0; $n--) {
                $nit .= mt_rand(0, 9);
            }
            try {
                NumeroIdentificacion::normalizar(T::NIT, $nit);
                $this->fail("Se aceptó el NIT sin guion {$nit}.");
            } catch (IdentificacionInvalida $e) {
                $this->assertSame(NumeroIdentificacion::MENSAJE_NIT_SIN_GUION, $e->getMessage());
            }
        }
    }

    public function test_mensaje_de_dv_incorrecto(): void
    {
        try {
            NumeroIdentificacion::normalizar(T::NIT, '900123456-7');
            $this->fail('Debía rechazar el DV.');
        } catch (IdentificacionInvalida $e) {
            $this->assertSame('El dígito de verificación del NIT no es correcto (debería ser 8).', $e->getMessage());
        }
    }

    public static function digitos(): array
    {
        // Calculados a mano con los pesos de la DIAN (3, 7, 13, 17, ...) de derecha a izquierda.
        return [
            ['800197268', 4], // NIT de la DIAN
            ['900123456', 8],
            ['860000000', 0], // 8*41 + 6*37 = 550, residuo 0 => DV 0
            ['860000004', 1], // 550 + 4*3 = 562, residuo 1 => DV 1
            ['9001234567', 0], // 715, residuo 0
        ];
    }

    #[DataProvider('digitos')]
    public function test_digito_de_verificacion(string $nit, int $dv): void
    {
        $this->assertSame($dv, NumeroIdentificacion::digitoVerificacion($nit));
    }
}
