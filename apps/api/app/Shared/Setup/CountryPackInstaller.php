<?php

namespace App\Shared\Setup;

/**
 * IMP-4 · PAI-1 · Instalación de paquetes de país pedida desde otro módulo (por ejemplo, el estudio contable que crea
 * a su cliente con las plantillas del país). La implementa el módulo de puesta en marcha.
 */
interface CountryPackInstaller
{
    /**
     * Aplica en la organización activa el paquete de su país, si existe. Idempotente.
     *
     * @return array{code: string, version: string}|null
     */
    public function applyDefault(?string $userId): ?array;
}
