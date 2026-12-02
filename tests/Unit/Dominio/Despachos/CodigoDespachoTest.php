<?php

namespace Tests\Unit\Dominio\Despachos;

use App\Dominio\Despachos\CodigoDespacho;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Códigos sintéticos con la estructura dpto(2) + municipio(3) + entidad(2) + especialidad(2) + número(3). */
class CodigoDespachoTest extends TestCase
{
    public function test_partes_del_codigo(): void
    {
        $this->assertSame([
            'departamento' => '08',
            'municipio' => '001',
            'entidad' => '31',
            'especialidad' => '10',
            'numero' => '009',
        ], CodigoDespacho::partes('080013110009'));
    }

    public function test_recorta_espacios_al_borde(): void
    {
        $this->assertSame('110013109032', CodigoDespacho::normalizar(' 110013109032 '));
        $this->assertSame('009', CodigoDespacho::partes(" 080013110009\t")['numero']);
    }

    public function test_once_digitos_de_excel_recuperan_el_cero_inicial(): void
    {
        // Excel guarda el código como número: 080013110009 → 80013110009.
        $this->assertSame('080013110009', CodigoDespacho::normalizar('80013110009', rellenar: true));
        $this->assertNull(CodigoDespacho::normalizar('80013110009'));
    }

    /** @return array<string, array{0: string}> */
    public static function invalidos(): array
    {
        return [
            'vacío' => [''],
            'corto' => ['08001311000'],
            'largo' => ['0800131100091'],
            'letras' => ['08001311000A'],
            'provisional' => ['P12345678901'],
            'radicado completo' => ['08001311000920240000100'],
            'con guiones' => ['08-001-31-10-009'],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_codigos_invalidos(string $codigo): void
    {
        $this->assertFalse(CodigoDespacho::valido($codigo));
        $this->assertNull(CodigoDespacho::normalizar($codigo));
        $this->expectException(InvalidArgumentException::class);
        CodigoDespacho::partes($codigo);
    }

    public function test_valido(): void
    {
        $this->assertTrue(CodigoDespacho::valido('110013109032'));
    }
}
