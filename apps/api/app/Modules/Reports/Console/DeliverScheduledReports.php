<?php

namespace App\Modules\Reports\Console;

use App\Modules\Reports\Application\ReportScheduler;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * RPT-5 · Entrega los reportes programados que vencen, en cada organización con el módulo contratado.
 */
final class DeliverScheduledReports extends Command
{
    protected $signature = 'reports:deliver-scheduled';

    protected $description = 'Ejecuta y entrega los reportes programados vencidos (RPT-5)';

    public function handle(TenantDirectory $tenants, ReportScheduler $scheduler, ModuleGate $modules): int
    {
        $count = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($scheduler, $modules, &$count): void {
                if ($modules->isEnabled('analytics')) {
                    $count += $scheduler->deliverDue();
                }
            });
        }
        $this->info((string) trans('reports.deliver_done', ['count' => $count]));

        return self::SUCCESS;
    }
}
