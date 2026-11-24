<?php

namespace Tests\Unit\Dominio;

use App\Dominio\Radicado;
use App\Dominio\RadicadoInvalido;
use PHPUnit\Framework\TestCase;

class RadicadoTest extends TestCase
{
    public function test_normaliza_separadores(): void
    {
        $this->assertSame(
            '05001310300120240000100',
            Radicado::desdeTexto(' 05001-31-03-001-2024-00001-00 ')->completo()
        );
    }

    public function test_normaliza_puntos_y_comillas(): void
    {
        $this->assertSame(
            '05001310300120240000100',
            Radicado::desdeTexto("'05001.31.03.001.2024.00001.00`")->completo()
        );
    }

    public function test_partes(): void
    {
        $r = Radicado::desdeTexto('05001310300120240000103');

        $this->assertSame('050013103001202400001', $r->base());
        $this->assertSame('03', $r->terminacion());
        $this->assertSame('050013103001', $r->codigoDespacho());
        $this->assertSame('2024', $r->anio());
        $this->assertSame('2024-00001-03', $r->formaCorta());
    }

    public function test_rechaza_22_24_y_21_digitos(): void
    {
        foreach (['0500131030012024000010' => '22', '050013103001202400001000' => '24', '050016000000202400001' => '21'] as $texto => $n) {
            try {
                Radicado::desdeTexto((string) $texto);
                $this->fail("Debió rechazar $texto");
            } catch (RadicadoInvalido $e) {
                $this->assertStringContainsString($n, $e->getMessage());
            }
        }
    }

    public function test_rechaza_caracteres_no_numericos(): void
    {
        $this->expectException(RadicadoInvalido::class);
        $this->expectExceptionMessage('no numéricos');
        Radicado::desdeTexto('0500131030012024000010A');
    }

    public function test_detecta_error_de_copia_sin_cero_inicial(): void
    {
        $otro = '05001310300120240000200';

        $this->assertSame($otro, Radicado::esProbableErrorDeCopia('50013103001202400002000', [$otro]));
        $this->assertNull(Radicado::esProbableErrorDeCopia('50013103001202400002000', []));
        $this->assertNull(Radicado::esProbableErrorDeCopia('123', [$otro]));
    }
}
