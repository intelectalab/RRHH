<?php

namespace App\Modules\Offboarding\Console;

use App\Modules\Offboarding\Application\OffboardingProcesses;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * OFF-3 · RN-OFF-09 · Envía las encuestas de salida que vencen hoy (anticipación de la plantilla o del parámetro
 * offboarding.encuesta_salida_dias_antes) por el módulo de encuestas, si la organización lo tiene. Idempotente.
 */
final class SendExitSurveys extends Command
{
    protected $signature = 'offboarding:send-exit-surveys';

    protected $description = 'Envía las encuestas de salida programadas para hoy';

    public function handle(TenantDirectory $tenants, OffboardingProcesses $processes, ModuleGate $modules): int
    {
        $sent = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $sent += TenancyScope::runAs($tenantId, fn (): int => $modules->isEnabled('onboarding') ? $processes->sendDueSurveys($modules->isEnabled('engagement')) : 0);
        }
        $this->info((string) trans('offboarding.surveys_sent', ['count' => $sent]));

        return self::SUCCESS;
    }
}
