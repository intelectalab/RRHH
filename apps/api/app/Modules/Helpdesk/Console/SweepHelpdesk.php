<?php

namespace App\Modules\Helpdesk\Console;

use App\Modules\Helpdesk\Application\HelpdeskSweeper;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * HSD-2 · HSD-3 · Avisos y escalamiento de SLA y cierres automáticos de la mesa de ayuda, en las organizaciones con el
 * módulo helpdesk activo (las solicitudes básicas de ESS-5 no tienen SLA configurable ni cierre automático).
 */
final class SweepHelpdesk extends Command
{
    protected $signature = 'helpdesk:sweep';

    protected $description = 'Avisa y escala los plazos de la mesa de ayuda y cierra las solicitudes sin respuesta';

    public function handle(TenantDirectory $tenants, HelpdeskSweeper $sweeper): int
    {
        $totals = ['warned' => 0, 'breached' => 0, 'closed' => 0];
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($sweeper, &$totals): void {
                if (! DB::table('tenant_modules')->where('module_code', 'helpdesk')->where('status', 'active')->exists()) {
                    return;
                }
                foreach ($sweeper->run() as $k => $v) {
                    $totals[$k] += $v;
                }
            });
        }
        $this->info("Avisos: {$totals['warned']} · Escalados: {$totals['breached']} · Cerradas: {$totals['closed']}");

        return self::SUCCESS;
    }
}
