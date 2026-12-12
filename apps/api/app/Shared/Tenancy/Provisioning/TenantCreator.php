<?php

namespace App\Shared\Tenancy\Provisioning;

/**
 * EST-2 · Alta de una organización nueva pedida desde otra organización (un estudio contable que crea a su cliente).
 * La implementa la consola de la plataforma, que es la única que crea organizaciones; quien la pide nunca toca
 * tablas de la plataforma.
 */
interface TenantCreator
{
    /**
     * Crea la organización con sus datos de inicio, la marca administrada por el estudio y registra el vínculo
     * estudio–cliente vigente desde hoy.
     *
     * @param  array{slug: string, name: string, legal_name: string, tax_id: string, admin_name: string, admin_email: string, payroll_regime?: string|null, module_codes: list<string>}  $input
     * @return array{tenant_id: string, slug: string}
     */
    public function createForPartner(string $partnerFirmId, string $countryCode, array $input): array;
}
