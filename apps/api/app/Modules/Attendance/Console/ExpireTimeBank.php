<?php

namespace App\Modules\Attendance\Console;

use App\Modules\Attendance\Application\TimeBank;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;

/**
 * BHO-5 · RN-BHO-04 · Cada día paga lo vencido de la bolsa de horas: el saldo de cada abono cuyo plazo terminó pasa a
 * planilla como horas extra por pagar con la sobretasa de su tramo. Idempotente: un lote pagado ya no tiene saldo.
 */
final class ExpireTimeBank extends Command
{
    protected $signature = 'time-bank:expire {--date= : Fecha de proceso (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Envía a planilla el saldo vencido de la bolsa de horas (BHO-5)';

    public function handle(TenantDirectory $tenants, TimeBank $bank, ModuleGate $modules): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : null;
        $total = ['lots' => 0, 'minutes' => 0];
        foreach ($tenants->operableTenantIds() as $tenantId) {
            TenancyScope::runAs($tenantId, function () use ($bank, $modules, $date, &$total): void {
                $modules->forget();
                if (! $modules->isEnabled('attendance')) {
                    return;
                }
                $r = $bank->expire($date);
                $total['lots'] += $r['lots'];
                $total['minutes'] += $r['minutes'];
            });
        }
        $this->info(sprintf('Lotes vencidos enviados a planilla: %d · horas: %s', $total['lots'], TimeBank::hm($total['minutes'])));

        return self::SUCCESS;
    }
}
