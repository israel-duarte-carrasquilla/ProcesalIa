<?php

namespace App\Enums;

enum Rol: string
{
    case Superadmin = 'superadmin';
    case FinanzasPlataforma = 'finanzas_plataforma';
    case AdminOrganizacion = 'admin_organizacion';
    case Abogado = 'abogado';
    case Asistente = 'asistente';
    case Analista = 'analista';
    case Finanzas = 'finanzas';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Superadmin => 'Superadministrador',
            self::FinanzasPlataforma => 'Finanzas plataforma',
            self::AdminOrganizacion => 'Administrador',
            self::Abogado => 'Abogado',
            self::Asistente => 'Asistente',
            self::Analista => 'Analista',
            self::Finanzas => 'Finanzas',
        };
    }

    public function esDePlataforma(): bool
    {
        return in_array($this, [self::Superadmin, self::FinanzasPlataforma], true);
    }

    public function veTodosLosCasosDeSuOrganizacion(): bool
    {
        return in_array($this, [self::AdminOrganizacion, self::Analista], true);
    }

    public function veContenidoDeCasos(): bool
    {
        return ! in_array($this, [self::Finanzas, self::FinanzasPlataforma], true);
    }

    /** Quién puede recibir casos asignados (manual o por importación). */
    public function puedeSerAsignado(): bool
    {
        return in_array($this, [self::AdminOrganizacion, self::Abogado, self::Asistente, self::Analista], true);
    }

    public function puedeModificarCasos(): bool
    {
        return in_array($this, [self::AdminOrganizacion, self::Abogado], true);
    }
}
