<?php

namespace App\Modules\Recruiting\Console;

use App\Modules\Recruiting\Application\JobOffers;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * ENT-5 · RN-ENT-05 · Ofertas enviadas que no se respondieron antes de su vencimiento: pasan a «Vencida» y la
 * posición queda libre para otra oferta. Idempotente.
 */
final class ExpireJobOffers extends Command
{
    protected $signature = 'offers:expire';

    protected $description = 'Vence las ofertas laborales enviadas sin respuesta dentro del plazo (ENT-5)';

    public function handle(TenantDirectory $tenants, JobOffers $offers, ModuleGate $modules): int
    {
        $total = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($offers, $modules, &$total): void {
                $modules->forget();
                if ($modules->isEnabled('recruiting')) {
                    $total += $offers->expireDue();
                }
            });
        }
        $this->info(sprintf('Ofertas vencidas: %d', $total));

        return self::SUCCESS;
    }
}
