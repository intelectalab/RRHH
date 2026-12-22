<?php

namespace App\Modules\Attendance\Console;

use App\Shared\Files\FileService;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ASI-3 · Tarea diaria: elimina del almacenamiento las selfies de marcación cuya conservación venció
 * (stored_files.retention_until, fijada con asistencia.selfie_retencion_dias al marcar). La marca no cambia (es
 * inalterable): solo deja de tener foto disponible. Corre organización por organización.
 */
final class PurgeExpiredSelfies extends Command
{
    protected $signature = 'attendance:purge-selfies {--date= : Fecha a aplicar (AAAA-MM-DD); por defecto hoy}';

    protected $description = 'Elimina las selfies de marcación con la conservación vencida (ASI-3)';

    public function handle(TenantDirectory $tenants, FileService $files): int
    {
        $option = $this->option('date');
        $date = is_string($option) && $option !== '' ? $option : LocalDate::string();
        $count = 0;
        foreach ($tenants->operableTenantIds() as $tenantId) {
            $count += TenancyScope::runAs($tenantId, function () use ($files, $date): int {
                $ids = DB::table('stored_files as f')
                    ->whereIn('f.id', DB::table('attendance_punches')->whereNotNull('selfie_file_id')->select('selfie_file_id'))
                    ->whereNull('f.deleted_at')->where('f.retention_until', '<', $date)->pluck('f.id');
                foreach ($ids as $id) {
                    $files->delete((string) $id);
                }

                return $ids->count();
            });
        }
        $this->info((string) trans('attendance.purge.done', ['count' => $count]));

        return self::SUCCESS;
    }
}
