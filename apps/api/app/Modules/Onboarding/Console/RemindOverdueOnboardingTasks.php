<?php

namespace App\Modules\Onboarding\Console;

use App\Modules\Onboarding\Application\FollowUpService;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;

/**
 * ONB-5 · RN-ONB-08 · Tarea diaria: recuerda las tareas de onboarding vencidas a su responsable y, pasado el plazo de
 * escalamiento (onboarding.escalamiento_dias), avisa al jefe del nuevo colaborador y a RRHH. Cada aviso sale una vez.
 * También crea los hitos de seguimiento de los procesos en curso que aún no los tienen (iniciados antes de ONB-5).
 */
final class RemindOverdueOnboardingTasks extends Command
{
    protected $signature = 'onboarding:remind-overdue {--date= : Fecha a aplicar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Recuerda y escala las tareas de onboarding vencidas (RN-ONB-08)';

    public function handle(TenantDirectory $tenants, FollowUpService $followUp): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $totals = ['reminded' => 0, 'escalated' => 0];
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $counts = TenancyScope::runAs($tenantId, function () use ($followUp, $date): array {
                foreach (OnboardingProcess::query()->where('kind', 'onboarding')->where('status', 'in_progress')
                    ->whereNotIn('id', fn ($q) => $q->select('onboarding_process_id')->from('onboarding_checkpoints'))->get() as $process) {
                    $followUp->createCheckpoints($process);
                }

                return $followUp->remindOverdue($date);
            });
            $totals['reminded'] += $counts['reminded'];
            $totals['escalated'] += $counts['escalated'];
        }
        $this->info((string) trans('onboarding.checkpoints.reminded', $totals));

        return self::SUCCESS;
    }
}
