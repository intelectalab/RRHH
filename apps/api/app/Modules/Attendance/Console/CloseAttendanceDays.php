<?php

namespace App\Modules\Attendance\Console;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · RN-ASI-05 · RN-ASI-06 · Al cerrar el día: calcula la víspera (y la antevíspera, por los turnos que
 * cruzan la medianoche) de cada relación activa de las organizaciones con asistencia. Así un día laborable sin
 * marcas ni ausencia queda como falta y una entrada sin salida, como marca incompleta. Idempotente.
 */
final class CloseAttendanceDays extends Command
{
    protected $signature = 'attendance:close-days {--date= : Fecha a cerrar (AAAA-MM-DD); por defecto ayer}';

    protected $description = 'Calcula los días de asistencia que ya cerraron (ASI-8)';

    public function handle(TenantDirectory $tenants, AttendanceDays $days, ModuleGate $modules): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : CarbonImmutable::yesterday()->toDateString();
        $from = CarbonImmutable::parse($date)->subDay()->toDateString();
        $total = ['days' => 0, 'changed' => 0, 'locked' => 0];
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($days, $modules, $from, $date, &$total): void {
                $modules->forget();
                if (! $modules->isEnabled('attendance')) {
                    return;
                }
                $employments = DB::table('employments')->whereNull('deleted_at')->whereIn('status', ['active', 'suspended', 'terminating'])
                    ->where('hire_date', '<=', $date)->pluck('id');
                foreach ($employments as $id) {
                    $r = $days->calculateRange((string) $id, $from, $date);
                    foreach ($r as $k => $v) {
                        $total[$k] += $v;
                    }
                }
            });
        }
        $this->info(sprintf('Días: %d · recalculados: %d · cerrados: %d', $total['days'], $total['changed'], $total['locked']));

        return self::SUCCESS;
    }
}
