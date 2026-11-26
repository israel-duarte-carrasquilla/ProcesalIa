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
        return [
            'NIT con puntos y DV' => [T::NIT, '800.197.268-4', '800197268-4'],
            'NIT sin DV' => [T::NIT, '900123456', '900123456'],
            'NIT con puntos sin DV' => [T::NIT, '900.123.456', '900123456'],
            'NIT 10 dígitos' => [T::NIT, '9001234567', '9001234567'],
            'NIT con espacios alrededor' => [T::NIT, ' 900123456-8 ', '900123456-8'],
            'CC con puntos' => [T::CC, '1.020.304.050', '1020304050'],
            'CC 5 dígitos' => [T::CC, '12345', '12345'],
            'CE alfanumérica' => [T::CE, 'AB123', 'AB123'],
            'CE 15' => [T::CE, str_repeat('A1', 7).'B', 'A1A1A1A1A1A1A1B'],
            'Pasaporte' => [T::PA, 'AX-12345', 'AX-12345'],
            'NIT extranjero' => [T::NIT_EXT, '12-3456789', '12-3456789'],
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
            'NIT 8 dígitos' => [T::NIT, '90012345'],
            'NIT 11 dígitos' => [T::NIT, '90012345678'],
            'NIT con letras' => [T::NIT, '90012345A'],
            'NIT DV de dos dígitos' => [T::NIT, '900123456-78'],
            'NIT DV incorrecto' => [T::NIT, '900.123.456-7'],
            'NIT vacío' => [T::NIT, ''],
            'CC 4 dígitos' => [T::CC, '1234'],
            'CC 11 dígitos' => [T::CC, '12345678901'],
            'CC con guion' => [T::CC, '12345-6'],
            'CE 2' => [T::CE, 'A1'],
            'CE 16' => [T::CE, str_repeat('A', 16)],
            'CE con guion' => [T::CE, 'AB-123'],
            'PA 2' => [T::PA, 'A1'],
            'PA 21' => [T::PA, str_repeat('A', 21)],
            'PA con espacio' => [T::PA, 'AB 123'],
            'NITE con punto' => [T::NIT_EXT, '12.345'],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_rechaza(T $tipo, string $entrada): void
    {
        $this->expectException(IdentificacionInvalida::class);
        NumeroIdentificacion::normalizar($tipo, $entrada);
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
