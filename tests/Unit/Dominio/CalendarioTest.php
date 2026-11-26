<?php

namespace Tests\Unit\Dominio;

use App\Dominio\Calendario\CalendarioHabil;
use App\Dominio\Calendario\Festivos;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class CalendarioTest extends TestCase
{
    private function bogota(string $fecha): DateTimeImmutable
    {
        return new DateTimeImmutable($fecha, new DateTimeZone('America/Bogota'));
    }

    public function test_pascua_2026_y_2027(): void
    {
        $this->assertSame('2026-04-05', Festivos::pascua(2026)->format('Y-m-d'));
        $this->assertSame('2027-03-28', Festivos::pascua(2027)->format('Y-m-d'));
    }

    public function test_festivos_2026_lista_completa(): void
    {
        $this->assertSame([
            '2026-01-01', '2026-01-12', '2026-03-23', '2026-04-02', '2026-04-03',
            '2026-05-01', '2026-05-18', '2026-06-08', '2026-06-15', '2026-06-29',
            '2026-07-20', '2026-08-07', '2026-08-17', '2026-10-12', '2026-11-02',
            '2026-11-16', '2026-12-08', '2026-12-25',
        ], Festivos::delAnio(2026));
    }

    public function test_festivos_2027_lista_completa(): void
    {
        $this->assertSame([
            '2027-01-01', '2027-01-11', '2027-03-22', '2027-03-25', '2027-03-26',
            '2027-05-01', '2027-05-10', '2027-05-31', '2027-06-07', '2027-07-05',
            '2027-07-20', '2027-08-07', '2027-08-16', '2027-10-18', '2027-11-01',
            '2027-11-15', '2027-12-08', '2027-12-25',
        ], Festivos::delAnio(2027));
    }

    public function test_festivos_2025_sin_duplicados(): void
    {
        $esperado = [
            '2025-01-01', '2025-01-06', '2025-03-24', '2025-04-17', '2025-04-18',
            '2025-05-01', '2025-06-02', '2025-06-23', '2025-06-30', '2025-07-20',
            '2025-08-07', '2025-08-18', '2025-10-13', '2025-11-03', '2025-11-17',
            '2025-12-08', '2025-12-25',
        ];
        $this->assertSame($esperado, Festivos::delAnio(2025));
        $this->assertCount(17, Festivos::delAnio(2025));
        $this->assertSame(Festivos::delAnio(2030), array_values(array_unique(Festivos::delAnio(2030))));
    }

    public function test_reyes_en_domingo_se_traslada_al_lunes_siguiente(): void
    {
        $this->assertContains('2030-01-07', Festivos::delAnio(2030));
        $this->assertNotContains('2030-01-06', Festivos::delAnio(2030));
    }

    public function test_festivo_trasladable_que_cae_lunes_no_se_mueve(): void
    {
        $this->assertContains('2026-06-29', Festivos::delAnio(2026));
        $this->assertContains('2026-10-12', Festivos::delAnio(2026));
    }

    public function test_fines_de_semana_no_son_habiles(): void
    {
        $c = new CalendarioHabil();
        $this->assertFalse($c->esHabil($this->bogota('2026-11-21'))); // sábado
        $this->assertFalse($c->esHabil($this->bogota('2026-11-22'))); // domingo
        $this->assertTrue($c->esHabil($this->bogota('2026-11-23'))); // lunes
    }

    public function test_festivo_entre_semana_no_es_habil(): void
    {
        $c = new CalendarioHabil();
        $this->assertFalse($c->esHabil($this->bogota('2026-12-08'))); // martes
        $this->assertFalse($c->esHabil($this->bogota('2026-11-02'))); // lunes trasladado
    }

    public function test_siguiente_habil_salta_fin_de_semana_y_lunes_festivo(): void
    {
        $c = new CalendarioHabil();
        // Viernes 30-oct-2026 -> lunes 2-nov es festivo -> martes 3-nov.
        $this->assertSame('2026-11-03', $c->siguienteHabil($this->bogota('2026-10-30'))->format('Y-m-d'));
        // Jueves 26-nov-2026 -> viernes 27-nov.
        $this->assertSame('2026-11-27', $c->siguienteHabil($this->bogota('2026-11-26'))->format('Y-m-d'));
    }

    public function test_evalua_en_bogota_si_la_fecha_viene_en_otra_zona(): void
    {
        $c = new CalendarioHabil();
        // 2026-11-23 02:00 UTC = domingo 22-nov 21:00 en Bogotá -> no hábil.
        $this->assertFalse($c->esHabil(new DateTimeImmutable('2026-11-23 02:00', new DateTimeZone('UTC'))));
        // 2026-11-24 03:00 Tokio = lunes 23-nov 13:00 en Bogotá -> hábil.
        $this->assertTrue($c->esHabil(new DateTimeImmutable('2026-11-24 03:00', new DateTimeZone('Asia/Tokyo'))));
    }

    public function test_siguiente_habil_devuelve_inmutable_sin_alterar_entrada(): void
    {
        $c = new CalendarioHabil();
        $entrada = new DateTimeImmutable('2026-11-26 10:00', new DateTimeZone('America/Bogota'));
        $salida = $c->siguienteHabil($entrada);
        $this->assertSame('2026-11-26 10:00', $entrada->format('Y-m-d H:i'));
        $this->assertSame('2026-11-27', $salida->format('Y-m-d'));
        $this->assertNotSame($entrada, $salida);
    }

    public function test_anterior_habil_salta_fines_de_semana_y_festivos(): void
    {
        $c = new CalendarioHabil();
        // Martes 3-nov-2026 -> lunes 2-nov es festivo -> viernes 30-oct.
        $this->assertSame('2026-10-30', $c->anteriorHabil($this->bogota('2026-11-03'))->format('Y-m-d'));
        // Jueves 26-nov-2026 -> miércoles 25-nov.
        $this->assertSame('2026-11-25', $c->anteriorHabil($this->bogota('2026-11-26'))->format('Y-m-d'));
    }
}
