<?php

namespace App\Modules\Onboarding\Console;

use App\Modules\Onboarding\Application\ProbationService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;

/**
 * ONB-6 · RN-ONB-10 · Tarea diaria: crea la evaluación del periodo de prueba para el jefe cuando faltan
 * onboarding.evaluacion_prueba_anticipacion_dias (o menos) para su fin, y le avisa. Solo en organizaciones con el
 * módulo de onboarding. Idempotente: una evaluación por relación laboral y fecha de fin.
 */
final class CreateProbationReviews extends Command
{
    protected $signature = 'onboarding:probation-reviews {--date= : Fecha a aplicar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Crea las evaluaciones del periodo de prueba que se acercan (RN-ONB-10)';

    public function handle(TenantDirectory $tenants, ProbationService $probation, ModuleGate $modules): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $total = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $total += TenancyScope::runAs($tenantId, function () use ($probation, $modules, $date): int {
                $modules->forget();

                return $modules->isEnabled('onboarding') ? $probation->createDue($date) : 0;
            });
        }
        $this->info((string) trans('onboarding.probation.created', ['count' => $total]));

        return self::SUCCESS;
    }
}
