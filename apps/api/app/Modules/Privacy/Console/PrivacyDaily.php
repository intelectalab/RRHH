<?php

namespace App\Modules\Privacy\Console;

use App\Modules\Privacy\Application\Alerts;
use App\Modules\Privacy\Application\Retention;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * PRI-2 · PRI-4 · PRI-6 · Tarea diaria: avisos de plazo de solicitudes de derechos e incidentes, y ejecución de las
 * políticas de retención que no piden aprobación (cada una deja su informe).
 */
final class PrivacyDaily extends Command
{
    protected $signature = 'privacy:daily';

    protected $description = 'Avisos de plazo de privacidad y políticas de retención automáticas (PRI-2, PRI-4, PRI-6)';

    public function handle(TenantDirectory $tenants, Alerts $alerts, Retention $retention, ModuleGate $modules): int
    {
        $requests = $incidents = $retained = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs((string) $tenantId, function () use ($alerts, $retention, $modules, &$requests, &$incidents, &$retained): void {
                if (! $modules->isEnabled('compliance')) {
                    return;
                }
                $sent = $alerts->sweep();
                $requests += $sent['requests'];
                $incidents += $sent['incidents'];
                $retained += $retention->runAutomatic();
            });
        }
        $this->info((string) trans('privacy.daily_done', ['requests' => $requests, 'incidents' => $incidents, 'retained' => $retained]));

        return self::SUCCESS;
    }
}
