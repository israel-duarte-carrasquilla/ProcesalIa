<?php

namespace Tests\Unit\Fuentes;

use App\Dominio\Estados\LectorEstadoJusticiaXxi;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\TextoPdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextoPdfTest extends TestCase
{
    /** PDF sintético mínimo (escrito a mano, Helvetica WinAnsi): nombres y radicados inventados. */
    private function pdf(): string
    {
        return file_get_contents(__DIR__.'/../../Fixtures/estados/estado_sintetico.pdf');
    }

    public function test_extrae_el_texto_con_tildes(): void
    {
        $texto = (new TextoPdf)->extraer($this->pdf());

        $this->assertStringContainsString("Juzgado Municipal - Civil 004 Soledad\n", $texto);
        $this->assertStringContainsString('Número de Registros: 2', $texto);
        $this->assertStringContainsString("08758400300420260012300 Procesos\nEjecutivos\n", $texto);
    }

    public function test_de_punta_a_punta_pdf_sintetico_a_estado_leido(): void
    {
        $e = (new LectorEstadoJusticiaXxi)->leer((new TextoPdf)->extraer($this->pdf()));

        $this->assertNotNull($e);
        $this->assertSame('Juzgado Municipal - Civil 004 Soledad', $e->juzgado);
        $this->assertSame('57', $e->numero);
        $this->assertSame('2026-03-03', $e->fecha);
        $this->assertSame(2, $e->registrosDeclarados);
        $this->assertFalse($e->incompleto);
        $this->assertCount(2, $e->filas);
        $this->assertSame('08758400300420260012300', $e->filas[0]->radicado23);
        $this->assertSame('2026-03-02', $e->filas[0]->fechaAuto);
        $this->assertSame('AUTO LIBRA MANDAMIENTO DE PAGO', $e->filas[0]->anotacion);
        $this->assertSame('08758400300420260045600', $e->filas[1]->radicado23);
        $this->assertSame('AUTO ADMITE', $e->filas[1]->anotacion);
    }

    /** @return array<string, array{string}> */
    public static function pdfsCorruptos(): array
    {
        return [
            'vacío' => [''],
            'html de error' => ['<html><body>Servicio no disponible</body></html>'],
            'cabecera PDF sin cuerpo' => ["%PDF-1.4\n%%EOF\n"],
        ];
    }

    #[DataProvider('pdfsCorruptos')]
    public function test_pdf_corrupto_lanza_error_fuente_formato(string $bytes): void
    {
        try {
            (new TextoPdf)->extraer($bytes);
            $this->fail('Se esperaba ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            $this->assertSame('portal', $e->fuente);
        }
    }

    public function test_pdf_truncado_lanza_error_fuente_formato(): void
    {
        $this->expectException(ErrorFuente::class);

        (new TextoPdf)->extraer(substr($this->pdf(), 0, 300));
    }

    public function test_pdf_demasiado_grande_lanza_error_fuente_sin_parsear(): void
    {
        try {
            (new TextoPdf(maxBytes: 1000))->extraer($this->pdf());
            $this->fail('Se esperaba ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            $this->assertStringContainsString('tamaño', $e->getMessage());
        }
    }

    public function test_el_limite_por_defecto_es_10_mb(): void
    {
        $this->assertSame(10 * 1024 * 1024, TextoPdf::MAX_BYTES);
    }
}
