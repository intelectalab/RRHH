<?php

namespace App\Modules\Performance\Console;

use App\Modules\Performance\Application\ReviewerNetwork;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RN-DES-08 · Recordatorio diario a los evaluadores con pendientes, desde tres días antes de la fecha límite hasta el
 * fin de los días de gracia (desempeno.dias_gracia). Un aviso por evaluador y día.
 */
final class RemindPendingReviews extends Command
{
    protected $signature = 'performance:remind-reviews';

    protected $description = 'Recuerda a los evaluadores sus evaluaciones de desempeño pendientes';

    public function handle(TenantDirectory $tenants, ReviewerNetwork $network, ParameterResolver $parameters): int
    {
        $sent = 0;
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($network, $parameters, &$sent): void {
                if (! DB::table('tenant_modules')->where('module_code', 'performance')->where('status', 'active')->exists()) {
                    return;
                }
                foreach (DB::table('performance_cycles')->whereNull('deleted_at')->where('status', 'in_progress')->whereNotNull('evaluation_due_on')->get() as $c) {
                    $due = CarbonImmutable::parse((string) $c->evaluation_due_on);
                    $grace = (int) ($parameters->value('desempeno.dias_gracia', $c->legal_entity_id) ?? 0);
                    if (LocalDate::today()->gte($due->subDays(3)) && LocalDate::today()->lte($due->addDays($grace))) {
                        $sent += $network->remind($c, false);
                    }
                }
            });
        }
        $this->info("Recordatorios enviados: {$sent}");

        return self::SUCCESS;
    }
}
