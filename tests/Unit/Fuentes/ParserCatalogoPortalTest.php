<?php

namespace Tests\Unit\Fuentes;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ParserCatalogoPortal;
use PHPUnit\Framework\TestCase;

/** Portada del portal: fixture SINTÉTICO con la estructura de los selects. */
class ParserCatalogoPortalTest extends TestCase
{
    private function html(): string
    {
        return (string) file_get_contents(__DIR__.'/../../Fixtures/portal/inicio_catalogo.html');
    }

    public function test_lee_despachos_y_filtros(): void
    {
        $c = (new ParserCatalogoPortal)->parsear($this->html());

        $this->assertSame([
            '110013109032' => 'JUZGADO 032 PENAL DEL CIRCUITO CON FUNCIÓN DE CONOCIMIENTO DE BOGOTÁ',
            '080013110009' => 'JUZGADO 009 DE FAMILIA DEL CIRCUITO DE BARRANQUILLA',
            '200134089002' => 'JUZGADO 002 PROMISCUO MUNICIPAL DE AGUSTÍN CODAZZI',
            '080013103002' => 'JUZGADO 002 CIVIL DEL CIRCUITO DE BARRANQUILLA & ANEXO',
        ], $c['despachos']);
        $this->assertSame(['08' => 'ATLÁNTICO', '11' => 'BOGOTÁ', '20' => 'CESAR'], $c['departamentos']);
        $this->assertSame(['02' => 'CORTE SUPREMA DE JUSTICIA', '22' => 'TRIBUNAL SUPERIOR', '31' => 'JUZGADO DE CIRCUITO', '40' => 'JUZGADO MUNICIPAL'], $c['entidades']);
        $this->assertSame(['03' => 'CIVIL', '09' => 'PENAL', '10' => 'FAMILIA', '89' => 'PROMISCUO'], $c['especialidades']);
        $this->assertSame(1, $c['descartados']);
    }

    public function test_sin_select_de_despachos_es_error_de_formato(): void
    {
        $this->expectException(ErrorFuente::class);
        (new ParserCatalogoPortal)->parsear('<html><body><select id="entidad"><option value="31">X</option></select></body></html>');
    }
}
