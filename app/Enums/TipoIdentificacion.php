<?php

namespace App\Enums;

/** Tipo de documento de identificación para la facturación de una organización. */
enum TipoIdentificacion: string
{
    case NIT = 'NIT';
    case CC = 'CC';
    case CE = 'CE';
    case PA = 'PA';
    case NIT_EXT = 'NITE';

    public function etiqueta(): string
    {
        return match ($this) {
            self::NIT => 'NIT',
            self::CC => 'Cédula de ciudadanía',
            self::CE => 'Cédula de extranjería',
            self::PA => 'Pasaporte',
            self::NIT_EXT => 'NIT de otro país',
        };
    }
}
