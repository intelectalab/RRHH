<?php

namespace App\Modules\Surveys\Infrastructure\Console;

use App\Modules\Surveys\Application\SurveyAutomation;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * ENC-3 · ENC-8 · Tarea por organización con el módulo de clima y encuestas: abre las programadas, cierra las vencidas,
 * recuerda a quienes no respondieron, invita a los nuevos ingresos en su hito, lanza los pulsos recurrentes y alerta
 * los planes de acción vencidos sin avance (RN-ENC-10). Idempotente.
 */
final class SweepSurveys extends Command
{
    protected $signature = 'surveys:sweep';

    protected $description = 'Abre, cierra y recuerda encuestas; invita por hito de ingreso; lanza pulsos y alerta planes vencidos (ENC-3, ENC-8)';

    public function handle(TenantDirectory $tenants, SurveyAutomation $automation, ModuleGate $modules): int
    {
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($automation, $modules, $tenant): void {
                if (! $modules->isEnabled('engagement')) {
                    return;
                }
                $r = $automation->sweep();
                $this->line("{$tenant}: {$r['opened']} abiertas, {$r['closed']} cerradas, {$r['reminded']} recordatorios, {$r['invited']} invitaciones, {$r['pulses']} pulsos, {$r['overdue_plans']} planes vencidos");
            });
        }

        return self::SUCCESS;
    }
}
