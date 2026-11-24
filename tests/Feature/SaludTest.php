<?php

namespace Tests\Feature;

use Tests\TestCase;

class SaludTest extends TestCase
{
    public function test_la_aplicacion_responde_y_usa_zona_de_bogota_para_mostrar(): void
    {
        $this->get('/up')->assertOk();

        $this->assertSame('America/Bogota', config('app.display_timezone'));
        $this->assertSame('UTC', config('app.timezone'));
    }
}
