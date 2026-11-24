<?php

namespace App\Enum;

/**
 * País del cliente según el prefijo de su Codigo_Calipso.
 * Convención confirmada por Calypso (ver CalypsoLeadtimeService::resolverDeposito):
 * "01" = Argentina, "02" = Uruguay. Paraguay ("03") todavía no está habilitado.
 */
enum PaisCliente: string
{
    case ARGENTINA = 'AR';
    case URUGUAY = 'UY';

    public static function fromCodigoCalipso(?string $codigoCalipso): self
    {
        if ($codigoCalipso !== null && str_starts_with($codigoCalipso, '02')) {
            return self::URUGUAY;
        }

        return self::ARGENTINA;
    }
}
