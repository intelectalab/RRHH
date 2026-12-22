<?php

namespace App\Modules\Compliance\Console;

use App\Modules\Compliance\Application\ComplianceLedger;
use App\Modules\Compliance\Application\MailboxNotices;
use App\Modules\Compliance\Application\ObligationEvaluator;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * CUM-2 · CUM-7 · CUM-8 · Tarea diaria por organización con el módulo contratado: reevalúa las obligaciones de cada
 * empresa (el semáforo cambia por fecha aunque nadie toque los datos), barre la casilla electrónica (vencimientos,
 * avisos y revisión diaria) y ancla las cabezas de cadena del libro con sello de tiempo.
 */
final class ComplianceDaily extends Command
{
    protected $signature = 'compliance:daily {--only= : evaluate, mailbox o anchor}';

    protected $description = 'Reevaluación de obligaciones, barrido de la casilla y ancla del libro (CUM-2, CUM-7, CUM-8)';

    public function handle(TenantDirectory $tenants, ObligationEvaluator $evaluator, MailboxNotices $mailbox, ComplianceLedger $ledger, ModuleGate $modules): int
    {
        $only = $this->option('only');
        $today = LocalDate::string();
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($only, $today, $evaluator, $mailbox, $ledger, $modules): void {
                if (! $modules->isEnabled('compliance')) {
                    return;
                }
                if ($only === null || $only === 'evaluate') {
                    foreach (DB::table('legal_entities')->whereNull('deleted_at')->pluck('id') as $entity) {
                        $evaluator->evaluateEntity((string) $entity, $today);
                    }
                }
                if ($only === null || $only === 'mailbox') {
                    $mailbox->sweep($today);
                }
                if (($only === null || $only === 'anchor') && DB::table('compliance_ledger_entries')->exists()) {
                    DB::transaction(fn () => $ledger->anchor());
                }
            });
        }
        $this->info((string) trans('compliance.daily_done'));

        return self::SUCCESS;
    }
}
