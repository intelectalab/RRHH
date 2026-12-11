<?php

namespace App\Modules\Expenses\Console;

use App\Modules\Expenses\Application\TravelAdvances;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * GAS-5 · RN-GAS-05 · Tarea diaria: los anticipos de viajes terminados pasan a «por rendir» y los que vencen el plazo
 * de rendición, a «vencido» con aviso al colaborador y a su jefe.
 */
final class SweepTravelAdvances extends Command
{
    protected $signature = 'expenses:sweep-advances';

    protected $description = 'Controla el plazo de rendición de los anticipos de viáticos (RN-GAS-05)';

    public function handle(TravelAdvances $advances): int
    {
        $total = 0;
        foreach (DB::table('tenants')->whereIn('status', ['trial', 'active', 'grace_period'])->pluck('id') as $tenant) {
            $total += TenancyScope::runAs((string) $tenant, fn (): int => $advances->sweep());
        }
        $this->info((string) trans('expenses.advances.swept', ['count' => $total]));

        return self::SUCCESS;
    }
}
