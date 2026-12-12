<?php

namespace App\Modules\Grievances\Infrastructure\Console;

use App\Modules\Grievances\Application\DisciplinaryCases;
use App\Modules\Grievances\Application\GrievanceSweep;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;


/**
 * DEN-6 · DEN-8 · DIS-2 · Barrido diario por organización con el módulo de denuncias y disciplina: vencimientos del
 * procedimiento, comunicaciones a la autoridad, resúmenes, apertura y vencimiento de descargos.
 */
final class SweepGrievances extends Command
{
    protected $signature = 'grievances:sweep';

    protected $description = 'Plazos de denuncias y hostigamiento, comunicaciones a la autoridad y descargos disciplinarios';

    public function handle(TenantDirectory $tenants, GrievanceSweep $grievances, DisciplinaryCases $discipline, ModuleGate $modules): int
    {
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($grievances, $discipline, $modules, $tenant): void {
                if (! $modules->isEnabled('grievances')) {
                    return;
                }
                $a = $grievances->run();
                $b = $discipline->sweep();
                $this->line("{$tenant}: ".json_encode($a + $b));
            });
        }

        return self::SUCCESS;
    }
}
