<?php

namespace Tests\Unit\Importacion;

use App\Importacion\LectorListado;
use PHPUnit\Framework\TestCase;

class LectorListadoTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/importacion/';

    public function test_lee_tabla_de_chats(): void
    {
        $filas = (new LectorListado)->desdeMarkdownDeChats(self::FIXTURES.'listado_chats.md');

        $this->assertCount(10, $filas);
        $this->assertSame([
            'fila' => 1,
            'grupo' => 'Chat Alfa',
            'radicado' => '05001310300120240000100',
            'juzgado_referencia' => '1 CIVIL DE PRUEBA',
        ], $filas[0]);
        $this->assertSame('Chat Beta', $filas[9]['grupo']);
    }

    public function test_lee_csv_con_punto_y_coma_y_bom(): void
    {
        $filas = (new LectorListado)->desdeCsv(self::FIXTURES.'casos.csv');

        $this->assertCount(2, $filas);
        $this->assertSame('05001310300120240000103', $filas[1]['radicado']);
        $this->assertSame('Juzgado 1 de prueba', $filas[0]['juzgado_referencia']);
        $this->assertSame('', $filas[0]['grupo']);
    }

    public function test_csv_con_coma_bom_y_columnas_opcionales(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($ruta, "\xEF\xBB\xBFRadicado,Abogado_Email\n05001310300120240000100,a@example.test\n");

        $filas = (new LectorListado)->desdeCsv($ruta);
        unlink($ruta);

        $this->assertSame('05001310300120240000100', $filas[0]['radicado']);
        $this->assertSame('a@example.test', $filas[0]['abogado_email']);
        $this->assertSame('', $filas[0]['juzgado_referencia']);
    }

    public function test_csv_sin_columna_radicado_falla(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($ruta, "numero;juzgado\n1;2\n");

        $this->expectException(\InvalidArgumentException::class);
        try {
            (new LectorListado)->desdeCsv($ruta);
        } finally {
            unlink($ruta);
        }
    }
}
