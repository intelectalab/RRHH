<?php

namespace App\Modules\Unions\Console;

use App\Modules\Unions\Application\CollectiveAgreements;
use App\Modules\Unions\Application\UnionLeaves;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SIN-3 · SIN-4 · Tarea diaria: aviso de convenios por vencer, vencimiento de los que pasaron su fin y saldos de
 * licencia sindical del año para los dirigentes vigentes.
 */
final class UnionsDaily extends Command
{
    protected $signature = 'unions:daily';

    protected $description = 'Convenios por vencer y vencidos; cupos de licencia sindical del año (SIN-3, SIN-4)';

    public function handle(TenantDirectory $tenants, CollectiveAgreements $agreements, UnionLeaves $leaves, ModuleGate $modules): int
    {
        $today = LocalDate::string();
        $year = (int) now()->format('Y');
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($agreements, $leaves, $modules, $today, $year): void {
                if (! $modules->isEnabled('compliance')) {
                    return;
                }
                $agreements->sweep($today);
                foreach (DB::table('union_memberships')->where('is_representative', true)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
                    ->distinct()->pluck('employment_id') as $e) {
                    $leaves->ensure((string) $e, $year);
                }
            });
        }
        $this->info((string) trans('unions.daily_done'));

        return self::SUCCESS;
    }
}
