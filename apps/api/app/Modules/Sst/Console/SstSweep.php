<?php

namespace App\Modules\Sst\Console;

use App\Modules\Sst\Application\CorrectiveActions;
use App\Modules\Sst\Application\Meetings;
use App\Modules\Sst\Application\OccupationalExams;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * SST-4 · SST-5 · SST-11 · Cada día, organización por organización: vence y escala medidas correctivas (RN-SST-06),
 * avisa los exámenes por vencer (RN-SST-05) y, el primer día del mes, revisa la sesión ordinaria mensual del comité
 * (RN-SST-17).
 */
final class SstSweep extends Command
{
    protected $signature = 'sst:sweep {--month= : Mes a revisar para la sesión mensual (AAAA-MM); por defecto el anterior, solo el día 1}';

    protected $description = 'Vence medidas, avisa exámenes por vencer y revisa la sesión mensual del comité (SST)';

    public function handle(TenantDirectory $tenants, CorrectiveActions $actions, OccupationalExams $exams, Meetings $meetings): int
    {
        $month = $this->option('month');
        $checkMonth = is_string($month) && $month !== '' ? $month : (now()->day === 1 ? now()->subMonth()->format('Y-m') : null);
        $totals = ['expired' => 0, 'escalated' => 0, 'exams' => 0, 'committees' => 0];
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($actions, $exams, $meetings, $checkMonth, &$totals): void {
                $r = $actions->sweep();
                $totals['expired'] += $r['expired'];
                $totals['escalated'] += $r['escalated'];
                $totals['exams'] += $exams->sweep();
                if ($checkMonth !== null) {
                    $totals['committees'] += $meetings->monthlyCheck($checkMonth)['checked'];
                }
            });
        }
        $this->info(json_encode($totals, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
