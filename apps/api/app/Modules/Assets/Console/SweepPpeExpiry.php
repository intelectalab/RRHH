<?php

namespace App\Modules\Assets\Console;

use App\Modules\Assets\Application\Ppe;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RN-ACT-06 · Tarea diaria: crea la tarea de reposición del EPP que vence dentro del aviso, en cada organización
 * con el módulo de activos.
 */
final class SweepPpeExpiry extends Command
{
    protected $signature = 'assets:sweep-ppe';

    protected $description = 'Crea las tareas de reposición del EPP por vencer (RN-ACT-06)';

    public function handle(Ppe $ppe): int
    {
        $total = 0;
        foreach (DB::table('tenants')->whereIn('status', ['trial', 'active', 'grace_period'])->pluck('id') as $tenant) {
            $total += TenancyScope::runAs((string) $tenant, fn (): int => $ppe->sweepExpiring());
        }
        $this->info((string) trans('assets.ppe.swept', ['count' => $total]));

        return self::SUCCESS;
    }
}
