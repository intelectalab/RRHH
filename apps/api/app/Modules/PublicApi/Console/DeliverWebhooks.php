<?php

namespace App\Modules\PublicApi\Console;

use App\Modules\PublicApi\Application\WebhookDeliveries;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * API-4 · Cada minuto: reintenta las entregas de webhook vencidas de cada organización (espera creciente, RN-API-05).
 */
final class DeliverWebhooks extends Command
{
    protected $signature = 'webhooks:deliver {--limit=100 : Entregas por organización en cada pasada}';

    protected $description = 'Reintenta las entregas de webhook vencidas (API-4)';

    public function handle(TenantDirectory $tenants, WebhookDeliveries $deliveries): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $total = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $total += TenancyScope::runAs($tenantId, fn (): int => $deliveries->runDue($limit));
        }
        $this->info((string) trans('public_api.deliveries_attempted', ['count' => $total]));

        return self::SUCCESS;
    }
}
