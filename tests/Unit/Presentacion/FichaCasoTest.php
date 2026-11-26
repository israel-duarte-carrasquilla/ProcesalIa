<?php

namespace Tests\Unit\Presentacion;

use App\Presentacion\FichaCaso;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FichaCasoTest extends TestCase
{
    public static function origenes(): array
    {
        return [
            'cpnu' => ['cpnu_fijacion', 'Fijación en CPNU', false],
            'portal' => ['portal_estado', 'Estado del portal', false],
            'propia' => ['propia', 'Propia', false],
            'estado leído' => ['estado_pdf', 'Estado leído (PDF)', false],
            'por confirmar' => ['por_confirmar', 'Por confirmar', true],
            'sin origen' => [null, 'Por confirmar', true],
        ];
    }

    #[DataProvider('origenes')]
    public function test_origen_de_la_fijacion_en_espanol(?string $origen, string $texto, bool $porConfirmar): void
    {
        $this->assertSame($texto, FichaCaso::origenFijacion($origen));
        $this->assertSame($porConfirmar, FichaCaso::porConfirmar($origen));
    }

    public function test_fecha_sin_hora_no_se_corre_un_dia(): void
    {
        // Un cast 'date' llega como medianoche UTC; convertirla a Bogotá daría el día anterior.
        $this->assertSame('19/05/2026', FichaCaso::fecha(CarbonImmutable::parse('2026-05-19 00:00:00', 'UTC')));
        $this->assertSame('—', FichaCaso::fecha(null));
    }

    public function test_fecha_y_hora_en_la_zona_de_presentacion(): void
    {
        $utc = CarbonImmutable::parse('2026-05-19 02:30:00', 'UTC');

        $this->assertSame('18/05/2026 21:30', FichaCaso::fechaHora($utc, 'America/Bogota'));
        $this->assertSame('—', FichaCaso::fechaHora(null, 'America/Bogota'));
    }

    public function test_termino(): void
    {
        $this->assertSame('20/05/2026 – 26/05/2026', FichaCaso::termino(
            CarbonImmutable::parse('2026-05-20', 'UTC'),
            CarbonImmutable::parse('2026-05-26', 'UTC'),
        ));
        $this->assertSame('—', FichaCaso::termino(null, null));
        $this->assertSame('desde 20/05/2026', FichaCaso::termino(CarbonImmutable::parse('2026-05-20', 'UTC'), null));
    }

    public static function confianzas(): array
    {
        return [
            ['seguro', 'Seguro'],
            ['alta', 'Alta'],
            ['por_revisar', 'Por revisar'],
            ['otra_cosa', 'Otra cosa'],
        ];
    }

    #[DataProvider('confianzas')]
    public function test_confianza_en_palabras(string $valor, string $texto): void
    {
        $this->assertSame($texto, FichaCaso::confianza($valor));
    }

    public function test_rol_de_la_parte(): void
    {
        $this->assertSame('Demandante', FichaCaso::rol('Demandante'));
        $this->assertSame('Sin rol', FichaCaso::rol(null));
        $this->assertSame('Sin rol', FichaCaso::rol('  '));
    }
}
