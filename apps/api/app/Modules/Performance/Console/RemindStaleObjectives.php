<?php

namespace App\Modules\Performance\Console;

use App\Modules\Performance\Application\Objectives;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;

/**
 * OKR-4 · RN-OKR-06 · Tarea diaria: recuerda a cada dueño sus objetivos activos sin actualización dentro de la
 * frecuencia del ciclo (o del parámetro objetivos.frecuencia_actualizacion_dias). Un recordatorio por intervalo.
 */
final class RemindStaleObjectives extends Command
{
    protected $signature = 'objectives:remind-stale {--date= : Fecha a aplicar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Recuerda los objetivos sin actualizar a sus dueños (RN-OKR-06)';

    public function handle(TenantDirectory $tenants, Objectives $objectives): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $count = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $count += TenancyScope::runAs($tenantId, fn (): int => $objectives->remindStale($date));
        }
        $this->info((string) trans('performance.objectives.reminded', ['count' => $count]));

        return self::SUCCESS;
    }
}
