<?php

namespace Tests\Unit\Enums;

use App\Enums\Rol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RolTest extends TestCase
{
    public static function tabla(): array
    {
        // rol => [plataforma, veTodos, veContenido, modifica, asignable]
        return [
            'superadmin' => [Rol::Superadmin, true, false, true, false, false],
            'finanzas_plataforma' => [Rol::FinanzasPlataforma, true, false, false, false, false],
            'admin_organizacion' => [Rol::AdminOrganizacion, false, true, true, true, true],
            'abogado' => [Rol::Abogado, false, false, true, true, true],
            'asistente' => [Rol::Asistente, false, false, true, false, true],
            'analista' => [Rol::Analista, false, true, true, false, true],
            'finanzas' => [Rol::Finanzas, false, false, false, false, false],
        ];
    }

    #[DataProvider('tabla')]
    public function test_capacidades_por_rol(Rol $rol, bool $plataforma, bool $veTodos, bool $veContenido, bool $modifica, bool $asignable): void
    {
        $this->assertSame($plataforma, $rol->esDePlataforma());
        $this->assertSame($veTodos, $rol->veTodosLosCasosDeSuOrganizacion());
        $this->assertSame($veContenido, $rol->veContenidoDeCasos());
        $this->assertSame($modifica, $rol->puedeModificarCasos());
        $this->assertSame($asignable, $rol->puedeSerAsignado());
    }

    public function test_valores_exactos(): void
    {
        $this->assertSame(
            ['superadmin', 'finanzas_plataforma', 'admin_organizacion', 'abogado', 'asistente', 'analista', 'finanzas'],
            array_map(fn (Rol $r) => $r->value, Rol::cases()),
        );
    }
}
