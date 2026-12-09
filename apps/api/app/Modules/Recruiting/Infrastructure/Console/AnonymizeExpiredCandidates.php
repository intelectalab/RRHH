<?php

namespace App\Modules\Recruiting\Infrastructure\Console;

use App\Modules\Recruiting\Application\Candidates;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * RN-ATS-04 · Anonimiza, en cada organización, las fichas de candidatos no contratados cuyo plazo de conservación
 * venció y que no tienen postulaciones abiertas. Corre a diario.
 */
final class AnonymizeExpiredCandidates extends Command
{
    protected $signature = 'recruiting:anonymize-expired';

    protected $description = 'Anonimiza los candidatos con el plazo de conservación vencido (RN-ATS-04)';

    public function handle(Candidates $candidates, TenantDirectory $tenants): int
    {
        $today = CarbonImmutable::now();
        $total = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $total += TenancyScope::runAs((string) $tenantId, fn (): int => $candidates->anonymizeExpired($today));
        }
        $this->info((string) trans('recruiting.candidates.anonymized_count', ['count' => $total]));

        return self::SUCCESS;
    }
}
