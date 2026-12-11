<?php

namespace App\Modules\Grievances\Infrastructure\Console;

use App\Modules\Grievances\Application\DisciplinaryCases;
use App\Modules\Grievances\Application\GrievanceSweep;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * DEN-6 · DEN-8 · DIS-2 · Barrido diario por organización con el módulo de denuncias y disciplina: vencimientos del
 * procedimiento, comunicaciones a la autoridad, resúmenes, apertura y vencimiento de descargos.
 */
final class SweepGrievances extends Command
{
    protected $signature = 'grievances:sweep';

    protected $description = 'Plazos de denuncias y hostigamiento, comunicaciones a la autoridad y descargos disciplinarios';

    public function handle(GrievanceSweep $grievances, DisciplinaryCases $discipline, ModuleGate $modules): int
    {
        foreach (DB::table('tenants')->where('status', 'active')->pluck('id') as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($grievances, $discipline, $modules, $tenant): void {
                $modules->forget();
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
