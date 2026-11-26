<?php

namespace Tests\Unit\Enums;

use App\Enums\TipoIdentificacion;
use PHPUnit\Framework\TestCase;

class TipoIdentificacionTest extends TestCase
{
    public function test_valores_y_etiquetas(): void
    {
        $this->assertSame(
            ['NIT' => 'NIT', 'CC' => 'Cédula de ciudadanía', 'CE' => 'Cédula de extranjería', 'PA' => 'Pasaporte', 'NITE' => 'NIT de otro país'],
            array_combine(
                array_map(fn ($t) => $t->value, TipoIdentificacion::cases()),
                array_map(fn ($t) => $t->etiqueta(), TipoIdentificacion::cases()),
            ),
        );
        $this->assertSame(TipoIdentificacion::NIT_EXT, TipoIdentificacion::from('NITE'));
    }
}
