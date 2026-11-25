<?php

namespace Tests\Unit\Presentacion;

use App\Presentacion\EstadoRecolector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EstadoRecolectorTest extends TestCase
{
    public static function duraciones(): array
    {
        return [
            'abierto' => [null, 'en curso'],
            'segundos' => [45, 'menos de 1 min'],
            'minutos' => [12 * 60 + 59, '12 min'],
            'hora y minutos' => [72 * 60, '1 h 12 min'],
            'horas exactas' => [2 * 3600, '2 h'],
            'días' => [86400 + 3 * 3600 + 5 * 60, '1 d 3 h 5 min'],
        ];
    }

    #[DataProvider('duraciones')]
    public function test_duracion_legible(?int $segundos, string $texto): void
    {
        $this->assertSame($texto, EstadoRecolector::duracion($segundos));
    }

    public function test_estado_http_marca_posible_bloqueo(): void
    {
        $this->assertSame('403 (posible bloqueo)', EstadoRecolector::estadoHttp(403));
        $this->assertSame('429 (posible bloqueo)', EstadoRecolector::estadoHttp(429));
        $this->assertSame('503', EstadoRecolector::estadoHttp(503));
        $this->assertSame('—', EstadoRecolector::estadoHttp(null));
        $this->assertTrue(EstadoRecolector::posibleBloqueo(429));
        $this->assertFalse(EstadoRecolector::posibleBloqueo(500));
    }

    public function test_resultado_de_revision(): void
    {
        $this->assertSame('Correcta', EstadoRecolector::resultado('ok'));
        $this->assertSame('Sin cambios', EstadoRecolector::resultado('sin_cambios'));
        $this->assertSame('Error', EstadoRecolector::resultado('error'));
        $this->assertSame('otro', EstadoRecolector::resultado('otro'));
    }
}
