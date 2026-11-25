<?php

namespace Tests\Unit\Recoleccion;

use App\Recoleccion\HorarioComunicaciones;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HorarioComunicacionesTest extends TestCase
{
    /** 2026-11-25 es miércoles hábil; 2026-11-28 sábado; 2026-12-08 festivo (martes). */
    public static function casos(): array
    {
        return [
            '06:59 hábil' => ['2026-11-25 06:59:59', false],
            '07:00 hábil' => ['2026-11-25 07:00:00', true],
            '18:59 hábil' => ['2026-11-25 18:59:59', true],
            '19:00 hábil' => ['2026-11-25 19:00:00', false],
            'sábado 10:00' => ['2026-11-28 10:00:00', false],
            'festivo 10:00' => ['2026-12-08 10:00:00', false],
        ];
    }

    #[DataProvider('casos')]
    public function test_ventana_en_bogota(string $bogota, bool $esperado): void
    {
        $momento = CarbonImmutable::parse($bogota, 'America/Bogota');

        $this->assertSame($esperado, (new HorarioComunicaciones)->permitido($momento));
    }

    public function test_convierte_utc_a_bogota(): void
    {
        $h = new HorarioComunicaciones;

        // 12:00 UTC = 07:00 Bogotá; 11:59 UTC = 06:59 Bogotá.
        $this->assertTrue($h->permitido(CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC')));
        $this->assertFalse($h->permitido(CarbonImmutable::parse('2026-11-25 11:59:59', 'UTC')));
        // 23:59 UTC del miércoles = 18:59 Bogotá: permitido. 00:00 UTC del jueves = 19:00 del miércoles.
        $this->assertTrue($h->permitido(CarbonImmutable::parse('2026-11-25 23:59:00', 'UTC')));
        $this->assertFalse($h->permitido(CarbonImmutable::parse('2026-11-26 00:00:00', 'UTC')));
    }

    public function test_domingo_noche_en_bogota_aunque_en_utc_sea_lunes(): void
    {
        // Lunes 03:00 UTC = domingo 22:00 Bogotá.
        $this->assertFalse((new HorarioComunicaciones)->permitido(CarbonImmutable::parse('2026-11-30 03:00:00', 'UTC')));
    }
}
