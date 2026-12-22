<?php

namespace App\Modules\Performance\Console;

use App\Modules\Performance\Application\Skills;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;

/**
 * CMP-3 · RN-CMP-06 · Tarea diaria: marca vencidas las certificaciones pasadas y avisa al titular y a su jefe las que
 * vencen dentro de habilidades.aviso_vencimiento_dias y las validaciones que deben revalidarse.
 */
final class SweepSkillValidity extends Command
{
    protected $signature = 'skills:sweep-validity {--date= : Fecha a aplicar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Vencimiento de certificaciones y revalidación de habilidades (CMP-3)';

    public function handle(TenantDirectory $tenants, Skills $skills): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $count = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $count += TenancyScope::runAs($tenantId, fn (): int => $skills->sweep($date));
        }
        $this->info((string) trans('performance.skills.swept', ['count' => $count]));

        return self::SUCCESS;
    }
}
