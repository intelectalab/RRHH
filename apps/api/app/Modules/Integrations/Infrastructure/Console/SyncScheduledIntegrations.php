<?php

namespace App\Modules\Integrations\Infrastructure\Console;

use App\Modules\Integrations\Application\Synchronizer;
use App\Modules\Integrations\Infrastructure\Models\Integration;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * INT-1 · Sincronización programada: cada hora pide la sincronización de las integraciones activas (o con error, para
 * reintentar) cuya última sincronización tiene más de config('integrations.sync_interval_minutes') minutos. Una
 * integración pausada no se toca (RN-INT-06).
 */
final class SyncScheduledIntegrations extends Command
{
    protected $signature = 'integrations:sync-scheduled';

    protected $description = 'Pide la sincronización programada de las integraciones activas (INT-1)';

    public function handle(TenantDirectory $tenants, ModuleGate $modules, Synchronizer $synchronizer, SyncHandlerRegistry $handlers): int
    {
        $minutes = max(5, (int) config('integrations.sync_interval_minutes', 60));
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($modules, $synchronizer, $handlers, $minutes, $tenant): void {
                if (! $modules->isEnabled('integrations')) {
                    return;
                }
                $requested = 0;
                $due = Integration::query()->whereIn('status', ['active', 'error'])
                    ->where(fn ($q) => $q->whereNull('last_sync_at')->orWhere('last_sync_at', '<', now()->subMinutes($minutes)))->get();
                foreach ($due as $i) {
                    $category = (string) DB::table('integration_connectors')->where('code', $i->connector_code)->value('category');
                    if (($handlers->for($category)?->resources() ?? []) === []) {
                        continue;
                    }
                    if (DB::table('integration_sync_runs')->where('integration_id', $i->id)->where('status', 'running')->exists()) {
                        continue;
                    }
                    try {
                        $synchronizer->request($i, null, null);
                        $requested++;
                    } catch (Throwable $e) {
                        $this->warn("{$tenant}: {$i->id} {$e->getMessage()}");
                    }
                }
                $this->line("{$tenant}: {$requested} sincronizaciones pedidas");
            });
        }

        return self::SUCCESS;
    }
}
