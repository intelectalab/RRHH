<?php

namespace App\Modules\Communications\Console;

use App\Modules\Communications\Application\Celebrations;
use App\Modules\Communications\Application\Posts;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tareas programadas de comunicación interna, por organización con el módulo engagement activo:
 *  - due: las publicaciones programadas salen en su fecha y las vencidas pasan al archivo (CIN-1).
 *  - reminders: recordatorio de lectura obligatoria al destinatario y luego a su jefe (RN-CIN-07).
 *  - celebrations: cumpleaños y aniversarios del día con las plantillas editables (CIN-4).
 */
final class RunCommunicationsSchedule extends Command
{
    protected $signature = 'announcements:run {task : due|reminders|celebrations}';

    protected $description = 'Publica lo programado, archiva lo vencido, recuerda lecturas pendientes y publica celebraciones';

    public function handle(TenantDirectory $tenants, Posts $posts, Celebrations $celebrations): int
    {
        $task = (string) $this->argument('task');
        if (! in_array($task, ['due', 'reminders', 'celebrations'], true)) {
            $this->error('Tarea desconocida: '.$task);

            return self::FAILURE;
        }
        $total = 0;
        foreach ($tenants->operableTenantIds() as $tenant) {
            TenancyScope::runAs((string) $tenant, function () use ($task, $posts, $celebrations, &$total): void {
                if (! DB::table('tenant_modules')->where('module_code', 'engagement')->where('status', 'active')->exists()) {
                    return;
                }
                $total += match ($task) {
                    'due' => array_sum($posts->publishDue()),
                    'reminders' => $posts->remindDue(),
                    'celebrations' => $celebrations->publishToday(),
                };
            });
        }
        $this->info("{$task}: {$total}");

        return self::SUCCESS;
    }
}
