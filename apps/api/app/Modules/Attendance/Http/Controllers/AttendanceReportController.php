<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\AttendancePeriods;
use App\Modules\Attendance\Application\AttendanceReports;
use App\Shared\Audit\AuditLogger;
use App\Shared\Permissions\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · ASI-10 · Cierre de la asistencia por periodo de planilla, tablero del día y registro de control de
 * asistencia para inspección. El alcance se aplica en la consulta.
 */
final class AttendanceReportController
{
    public function __construct(
        private readonly AttendancePeriods $periods,
        private readonly AttendanceReports $reports,
        private readonly DataScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    public function period(string $period): JsonResponse
    {
        return response()->json(['data' => $this->periods->summary($period)]);
    }

    public function close(Request $request, string $period): JsonResponse
    {
        return response()->json(['data' => $this->periods->close($period, $this->userId($request))]);
    }

    public function reopen(Request $request, string $period): JsonResponse
    {
        // Un periodo de otra organización es 404 antes de validar el cuerpo.
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $period) === 1 && DB::table('payroll_periods')->where('id', $period)->exists(), 404);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->periods->reopen($period, (string) $input['reason'], $this->userId($request))]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $input = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'site_id' => ['sometimes', 'uuid'],
            'legal_entity_id' => ['sometimes', 'uuid'],
        ]);
        $tz = DB::table('legal_entities')->when(isset($input['legal_entity_id']), fn ($q) => $q->where('id', $input['legal_entity_id']))->orderBy('created_at')->value('timezone');
        $date = (string) ($input['date'] ?? CarbonImmutable::now(is_string($tz) && $tz !== '' ? $tz : (string) config('app.timezone', 'UTC'))->toDateString());
        $query = $this->employments($request, 'time.attendance_days.view', $input['legal_entity_id'] ?? null);
        if (isset($input['site_id'])) {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('employment_assignments as a')->whereColumn('a.employment_id', 'employments.id')
                ->where('a.site_id', $input['site_id'])->whereNull('a.deleted_at')->where('a.valid_from', '<=', $date)
                ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date)));
        }

        return response()->json(['data' => $this->reports->dashboard($query, $date)]);
    }

    public function legalRegister(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'legal_entity_id' => ['sometimes', 'uuid'],
            'employment_id' => ['sometimes', 'uuid'],
        ]);
        $query = $this->employments($request, 'time.attendance_days.export_legal', $input['legal_entity_id'] ?? null);
        if (isset($input['employment_id'])) {
            $query->where('employments.id', $input['employment_id']);
        }
        $result = $this->reports->legalRegister($query, (string) $input['from'], (string) $input['to']);
        $this->audit->record('attendance.legal_register.generated', 'attendance_legal_register', null, null,
            ['from' => $input['from'], 'to' => $input['to'], 'rows' => count($result['rows']), 'legal_entity_id' => $input['legal_entity_id'] ?? null]);

        return response()->json(['data' => $result['rows'], 'meta' => ['total' => count($result['rows']), 'from' => $input['from'], 'to' => $input['to'],
            'retention_years' => $result['retention_years']]]);
    }

    private function employments(Request $request, string $permission, ?string $legalEntityId): Builder
    {
        $query = DB::table('employments')->whereNull('employments.deleted_at')->whereNotIn('employments.status', ['cancelled', 'pending']);
        $this->scope->applyEmployment($query, $request, $permission, 'employments.id');
        if ($legalEntityId !== null) {
            $query->where('employments.legal_entity_id', $legalEntityId);
        }

        return $query;
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
