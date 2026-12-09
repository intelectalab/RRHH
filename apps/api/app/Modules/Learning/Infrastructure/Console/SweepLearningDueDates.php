<?php

namespace App\Modules\Learning\Infrastructure\Console;

use App\Modules\Learning\Application\Certificates;
use App\Modules\Learning\Application\Enrollments;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * LMS-6 · RN-LMS-02 · RN-LMS-03 · Tarea diaria por organización con el módulo de aprendizaje: vence las inscripciones
 * con fecha límite superada (aviso al colaborador, su jefe y quien asignó), recuerda las que vencen pronto y avisa los
 * certificados por vencer creando la inscripción de recertificación.
 */
final class SweepLearningDueDates extends Command
{
    protected $signature = 'learning:sweep';

    protected $description = 'Vence inscripciones, recuerda fechas límite y avisa certificados por vencer (LMS-6, LMS-4)';

    public function handle(TenantDirectory $tenants, Enrollments $enrollments, Certificates $certificates, ModuleGate $modules): int
    {
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($enrollments, $certificates, $modules, $tenant): void {
                if (! $modules->isEnabled('learning')) {
                    return;
                }
                $due = $enrollments->sweepDueDates();
                $expiring = $certificates->sweepExpiring(fn (string $course, string $employment, string $due, bool $mandatory): ?string => $enrollments->enroll($course, $employment, $due, $mandatory, 'compliance', null));
                $this->line("{$tenant}: {$due['overdue']} vencidas, {$due['reminded']} recordatorios, {$expiring} certificados por vencer");
            });
        }

        return self::SUCCESS;
    }
}
