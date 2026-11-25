<?php

namespace Tests\Unit\Support;

use App\Support\EnlaceRama;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnlaceRamaTest extends TestCase
{
    public static function seguros(): array
    {
        return [
            'portal' => ['https://publicacionesprocesales.ramajudicial.gov.co/documents/1/2/x.pdf/abc?version=1.0'],
            'cpnu con puerto' => ['https://consultaprocesos.ramajudicial.gov.co:448/api/v2/Descarga/Documento/9'],
            'mayúsculas en el host' => ['https://Publicaciones.RamaJudicial.gov.co/x'],
            'guion interno y varios niveles' => ['https://consulta-procesos.sub1.ramajudicial.gov.co/x'],
        ];
    }

    #[DataProvider('seguros')]
    public function test_acepta_https_de_la_rama(string $url): void
    {
        $this->assertSame($url, EnlaceRama::seguro($url));
    }

    public static function inseguros(): array
    {
        return [
            'null' => [null],
            'vacío' => [''],
            'http' => ['http://publicacionesprocesales.ramajudicial.gov.co/x.pdf'],
            'javascript' => ['javascript:alert(1)'],
            'otro dominio' => ['https://ejemplo.com/x.pdf'],
            'sufijo engañoso' => ['https://ramajudicial.gov.co.ejemplo.com/x'],
            'sin punto antes' => ['https://falsoramajudicial.gov.co/x'],
            'dominio raíz sin subdominio' => ['https://ramajudicial.gov.co/x'],
            'con usuario' => ['https://usuario@publicaciones.ramajudicial.gov.co/x'],
            'relativo' => ['/documents/1/2/x.pdf'],
            'protocolo relativo' => ['//publicaciones.ramajudicial.gov.co/x'],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'espacios' => [' https://publicaciones.ramajudicial.gov.co/x'],
            'etiqueta vacía' => ['https://a..ramajudicial.gov.co/x'],
            'solo el punto inicial' => ['https://.ramajudicial.gov.co/x'],
            'guion al inicio' => ['https://-a.ramajudicial.gov.co/x'],
            'guion al final' => ['https://a-.ramajudicial.gov.co/x'],
            'guion bajo' => ['https://a_b.ramajudicial.gov.co/x'],
            'punto final' => ['https://publicaciones.ramajudicial.gov.co./x'],
        ];
    }

    #[DataProvider('inseguros')]
    public function test_rechaza_lo_demas(?string $url): void
    {
        $this->assertNull(EnlaceRama::seguro($url));
    }
}
