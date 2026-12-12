<?php

namespace App\Modules\Analytics\Console;

use App\Modules\Analytics\Application\AnalyticsLoader;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * ANA-1 · Carga completa nocturna de la capa analítica de cada organización con el módulo contratado.
 * Cada carga queda en analytics_load_runs con su hora y resultado.
 */
final class RefreshAnalytics extends Command
{
    protected $signature = 'analytics:refresh';

    protected $description = 'Reconstruye la capa analítica de cada organización (ANA-1)';

    public function handle(TenantDirectory $tenants, AnalyticsLoader $loader, ModuleGate $modules): int
    {
        $count = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($loader, $modules, &$count): void {
                if (! $modules->isEnabled('analytics')) {
                    return;
                }
                $loader->full('schedule');
                $count++;
            });
        }
        $this->info((string) trans('analytics.refresh_done', ['count' => $count]));

        return self::SUCCESS;
    }
}
