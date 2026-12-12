<?php

namespace App\Modules\Compliance\Domain\Ports;

/**
 * CUM-8 · Autoridad de sellado de tiempo (RFC 3161) para el ancla periódica del libro de cumplimiento. El proveedor
 * real va detrás de este puerto; en desarrollo y pruebas se usa el adaptador falso (regla 8).
 */
interface TimestampAuthority
{
    /**
     * Sella una huella SHA-256 (hexadecimal) y devuelve el token del sello y el nombre de la autoridad.
     *
     * @return array{token: string, authority: string}
     */
    public function stamp(string $sha256Hex): array;
}
