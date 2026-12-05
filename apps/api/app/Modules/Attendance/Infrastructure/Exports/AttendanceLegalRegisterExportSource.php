<?php

namespace App\Modules\Attendance\Infrastructure\Exports;

use App\Modules\Attendance\Application\AttendanceReports;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exports\ExportSource;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-10 · El registro de control de asistencia (RN-ASI-02) se exporta con el servicio común (UI-11): una fila
 * por trabajador y fecha, con la bitácora de correcciones y su motivo, en el alcance de quien lo genera.
 */
final class AttendanceLegalRegisterExportSource implements ExportSource
{
    public function __construct(private readonly AttendanceReports $reports, private readonly DataScope $scope) {}

    public function resource(): string
    {
        return 'attendance_legal_register';
    }

    public function permission(): string
    {
        return 'time.attendance_days.export_legal';
    }

    public function filters(): array
    {
        return ['from', 'to', 'legal_entity_id', 'employment_id'];
    }

    public function build(array $filters, Request $request, EffectivePermissions $permissions, int $limit): array
    {
        $from = (string) ($filters['from'] ?? '');
        $to = (string) ($filters['to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1 || $to < $from) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.reports.range_required'));
        }
        $query = DB::table('employments')->whereNull('employments.deleted_at')->whereNotIn('employments.status', ['cancelled', 'pending']);
        $this->scope->applyEmployment($query, $request, $this->permission(), 'employments.id');
        if (($filters['legal_entity_id'] ?? '') !== '') {
            $query->where('employments.legal_entity_id', $filters['legal_entity_id']);
        }
        if (($filters['employment_id'] ?? '') !== '') {
            $query->where('employments.id', $filters['employment_id']);
        }
        $result = $this->reports->legalRegister($query, $from, $to, $limit);

        return [
            'columns' => ['legal_entity_name', 'tax_id', 'person_name', 'document_type', 'document_number', 'date', 'time_in', 'time_out', 'worked_hours', 'overtime_hours', 'corrections'],
            'rows' => array_map(fn (array $r): array => [
                $r['legal_name'], $r['tax_id'], $r['person_name'], strtoupper((string) $r['document_type']), (string) $r['document_number'], $r['date'],
                (string) $r['time_in'], (string) $r['time_out'], AttendanceReports::hm($r['worked_minutes']), AttendanceReports::hm($r['overtime_minutes']),
                implode(' | ', array_map(fn (array $c): string => trim(($c['original'] ?? '—').' → '.($c['corrected'] ?? (string) trans('attendance.reports.annulled')).': '.$c['reason']), $r['corrections'])),
            ], $result['rows']),
            'sensitive' => [],
            'truncated' => $result['truncated'],
        ];
    }
}
