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
        $estados = (new LectorEstadoJusticiaXxi)->leer((new TextoPdf)->extraer($this->pdf()));

        $this->assertCount(1, $estados);
        $e = $estados[0];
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
        $this->assertErrorFormato(fn () => (new TextoPdf(maxBytes: 1000))->extraer($this->pdf()), 'tamaño');
    }

    public function test_limites_por_defecto(): void
    {
        $this->assertSame(5 * 1024 * 1024, TextoPdf::MAX_BYTES);
        $this->assertSame(2 * 1024 * 1024, TextoPdf::MAX_BYTES_FLUJO);
        $this->assertSame(8 * 1024 * 1024, TextoPdf::MAX_BYTES_DECODIFICADOS);
        $this->assertSame(200, TextoPdf::MAX_FLUJOS);
    }

    public function test_pdf_de_mas_de_5_mb_se_rechaza(): void
    {
        $bytes = "%PDF-1.4\n".str_repeat('%', 5 * 1024 * 1024);

        $this->assertErrorFormato(fn () => (new TextoPdf)->extraer($bytes), 'tamaño');
    }

    public function test_bomba_de_compresion_se_rechaza_rapido_y_con_poca_memoria(): void
    {
        // Flujo de ~50 KB que se infla a 50 MB, comprimido por trozos para no gastar memoria aquí.
        $z = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $comprimido = '';
        $trozo = str_repeat("\0", 1024 * 1024);
        for ($i = 0; $i < 50; $i++) {
            $comprimido .= deflate_add($z, $trozo, ZLIB_NO_FLUSH);
        }
        $comprimido .= deflate_add($z, '', ZLIB_FINISH);
        unset($trozo);
        $pdf = $this->pdfConFlujos([$comprimido]);
        $this->assertLessThan(100 * 1024, strlen($pdf));

        memory_reset_peak_usage();
        $antes = memory_get_usage();
        $inicio = microtime(true);
        $this->assertErrorFormato(fn () => (new TextoPdf)->extraer($pdf), 'flujo');
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $antes);
        $this->assertLessThan(2.0, microtime(true) - $inicio);
    }

    public function test_flujo_de_mas_de_2_mb_decodificados_se_rechaza(): void
    {
        $pdf = $this->pdfConFlujos([gzcompress(str_repeat('A', 2 * 1024 * 1024 + 1))]);

        $this->assertErrorFormato(fn () => (new TextoPdf)->extraer($pdf), 'flujo');
    }

    public function test_total_decodificado_de_mas_de_8_mb_se_rechaza(): void
    {
        $flujo = gzcompress(str_repeat('A', 1900 * 1024)); // cada uno bajo el tope por flujo
        $pdf = $this->pdfConFlujos(array_fill(0, 5, $flujo));

        $this->assertErrorFormato(fn () => (new TextoPdf)->extraer($pdf), 'total');
    }

    public function test_mas_de_200_flujos_se_rechaza(): void
    {
        $pdf = $this->pdfConFlujos(array_fill(0, 201, gzcompress('BT ET')));

        $this->assertErrorFormato(fn () => (new TextoPdf)->extraer($pdf), 'flujos');
    }

    public function test_flujos_dentro_de_los_topes_se_leen(): void
    {
        $contenido = "BT /F1 9 Tf 40 800 Td (Hola Mundo) Tj ET\n".str_repeat("% relleno\n", 100000);
        $pdf = $this->pdfConFlujos([gzcompress($contenido)]);

        $this->assertStringContainsString('Hola Mundo', (new TextoPdf)->extraer($pdf));
    }

    /** @return array<string, array{string}> */
    public static function filtrosNoVerificables(): array
    {
        return [
            'LZW' => ['/LZWDecode'],
            'RunLength' => ['/RunLengthDecode'],
            'Flate después de otro filtro' => ['[/ASCII85Decode /FlateDecode]'],
            'filtro por referencia' => ['9 0 R'],
        ];
    }

    #[DataProvider('filtrosNoVerificables')]
    public function test_filtros_cuyo_tamano_no_se_puede_verificar_se_rechazan(string $filtro): void
    {
        $pdf = $this->pdfConFlujos(['xyz'], $filtro);

        $this->assertErrorFormato(fn () => (new TextoPdf)->extraer($pdf), 'filtro');
    }

    private function assertErrorFormato(callable $f, string $enMensaje): void
    {
        try {
            $f();
            $this->fail('Se esperaba ErrorFuente');
        } catch (ErrorFuente $e) {
            $this->assertSame(ErrorFuente::FORMATO, $e->tipo);
            $this->assertSame('portal', $e->fuente);
            $this->assertStringContainsString($enMensaje, $e->getMessage());
        }
    }

    /**
     * PDF mínimo de una página cuyo contenido son los flujos dados (ya codificados con $filtro).
     *
     * @param  list<string>  $flujos
     */
    private function pdfConFlujos(array $flujos, string $filtro = '/FlateDecode'): string
    {
        $n = count($flujos);
        $refs = implode(' ', array_map(fn ($i) => (5 + $i).' 0 R', range(0, $n - 1)));
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents [{$refs}] >>",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        foreach ($flujos as $f) {
            $objs[] = '<< /Length '.strlen($f)." /Filter {$filtro} >>\nstream\n{$f}\nendstream";
        }
        $pdf = "%PDF-1.4\n";
        $off = [];
        foreach ($objs as $i => $o) {
            $off[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
        }
        $x = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($off as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf."trailer\n<< /Size ".(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n{$x}\n%%EOF\n";
    }
}
