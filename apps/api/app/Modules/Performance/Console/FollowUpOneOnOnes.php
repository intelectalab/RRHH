<?php

namespace App\Modules\Performance\Console;

use App\Modules\Performance\Application\OneOnOnes;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;

/**
 * FBK-1 · FBK-2 · Tarea diaria de las reuniones 1:1: cierra las series cuyo jefe cambió (RN-FBK-04), recuerda a
 * ambos un 1:1 que no se hizo dentro de su frecuencia (RN-FBK-06) y avisa los compromisos vencidos. Cada aviso sale una
 * vez. Solo en organizaciones con el módulo de desempeño.
 */
final class FollowUpOneOnOnes extends Command
{
    protected $signature = 'performance:one-on-ones {--date= : Fecha a aplicar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Seguimiento de reuniones 1:1 y compromisos (RN-FBK-04, RN-FBK-06)';

    public function handle(TenantDirectory $tenants, OneOnOnes $oneOnOnes, ModuleGate $modules): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $totals = ['closed' => 0, 'reminded' => 0, 'overdue' => 0];
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $counts = TenancyScope::runAs($tenantId, function () use ($oneOnOnes, $modules, $date): array {
                $modules->forget();

                return $modules->isEnabled('performance') ? $oneOnOnes->daily($date) : ['closed' => 0, 'reminded' => 0, 'overdue' => 0];
            });
            foreach ($counts as $k => $v) {
                $totals[$k] += $v;
            }
        }
        $this->info((string) trans('performance.one_on_ones.daily', $totals));

        return self::SUCCESS;
    }
}
