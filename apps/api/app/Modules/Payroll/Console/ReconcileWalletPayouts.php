<?php

namespace App\Modules\Payroll\Console;

use App\Modules\Payroll\Application\Loans\WalletPayouts;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * PRE-5 · Concilia con el proveedor de billetera los pagos de adelantos que quedaron pendientes: los confirmados
 * pasan a «Pagado» y los rechazados se revierten. Organización por organización.
 */
final class ReconcileWalletPayouts extends Command
{
    protected $signature = 'advances:reconcile-wallet-payouts';

    protected $description = 'Concilia los pagos de adelantos por billetera digital (PRE-5)';

    public function handle(TenantDirectory $tenants, WalletPayouts $payouts): int
    {
        $done = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $done += TenancyScope::runAs($tenantId, fn (): int => $payouts->reconcile());
        }
        $this->info((string) trans('payroll.advances.reconciled', ['count' => $done]));

        return self::SUCCESS;
    }
}
