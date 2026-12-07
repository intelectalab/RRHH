<?php

namespace App\Modules\Attendance\Infrastructure\Exports;

use App\Modules\Attendance\Application\OvertimeReport;
use App\Modules\Attendance\Application\TimeBank;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * BHO-5 · El reporte de sobretiempo por unidad (horas pagadas, compensadas y pendientes) se exporta con el servicio
 * común (UI-11), en el alcance de quien lo genera.
 */
final class OvertimeReportExportSource implements ExportSource
{
    public function __construct(private readonly OvertimeReport $report, private readonly DataScope $scope) {}

    public function resource(): string
    {
        return 'overtime_report';
    }

    public function permission(): string
    {
        return 'time.overtime_requests.view';
    }

    public function filters(): array
    {
        return ['from', 'to', 'group_by'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $from = (string) ($filters['from'] ?? '');
        $to = (string) ($filters['to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.reports.range_required'));
        }
        $query = DB::table('employments')->whereNull('employments.deleted_at');
        $this->scope->applyEmployment($query, $request, $this->permission(), 'employments.id');
        $rows = $this->report->build($query, $from, $to, (string) ($filters['group_by'] ?? 'org_unit'));

        return [
            'columns' => ['group_name', 'people', 'paid_hours', 'banked_hours', 'pending_hours', 'rejected_hours', 'bank_used_hours', 'bank_expired_paid_hours', 'bank_balance_hours'],
            'rows' => array_map(fn (array $r): array => [
                (string) ($r['group_name'] ?? '—'), (string) $r['people'], TimeBank::hm($r['paid_minutes']), TimeBank::hm($r['banked_minutes']), TimeBank::hm($r['pending_minutes']),
                TimeBank::hm($r['rejected_minutes']), TimeBank::hm($r['bank_used_minutes']), TimeBank::hm($r['bank_expired_paid_minutes']), TimeBank::hm($r['bank_balance_minutes']),
            ], array_slice($rows, 0, $limit)),
            'sensitive' => [],
            'truncated' => count($rows) > $limit,
        ];
    }
}
