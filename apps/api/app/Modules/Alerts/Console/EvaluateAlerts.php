<?php

namespace App\Modules\Alerts\Console;

use App\Modules\Alerts\Application\AlertEngine;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;

/**
 * ALE-1 · Tarea diaria: evalúa las reglas de alerta activas de cada organización con el módulo de analítica.
 */
final class EvaluateAlerts extends Command
{
    protected $signature = 'alerts:evaluate {--date= : Fecha a evaluar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Evalúa las reglas de alerta explicada de cada organización (ALE-1)';

    public function handle(TenantDirectory $tenants, AlertEngine $engine, ModuleGate $modules): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $totals = ['rules' => 0, 'raised' => 0, 'updated' => 0, 'resolved' => 0, 'woken' => 0];
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $counts = TenancyScope::runAs($tenantId, function () use ($engine, $modules, $date): array {
                $modules->forget();

                return $modules->isEnabled('analytics') ? $engine->evaluate($date) : [];
            });
            foreach ($counts as $k => $n) {
                $totals[$k] += $n;
            }
        }
        $this->info((string) trans('alerts.evaluated', $totals));

        return self::SUCCESS;
    }
}
