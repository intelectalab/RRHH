<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Models\AttendancePeriodClosing;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · RN-ASI-13 · Cierre de la asistencia de un periodo de planilla.
 *
 * Cerrar recalcula los días del corte (attendance_from/to del periodo, o sus fechas) de la población del grupo de
 * planilla y los bloquea: desde ahí no se admiten correcciones ni recálculos. Reabrir exige permiso, motivo y que
 * el periodo de planilla siga abierto; si ya se cerró, lo que cambie después llega como diferencia al siguiente.
 * Asistencia lee planilla y Core HR por tablas (no importa sus clases).
 */
final class AttendancePeriods
{
    /** Estados del periodo de planilla en que la asistencia todavía puede reabrirse (PER-1). */
    private const PAYROLL_OPEN = ['open', 'calculated'];

    public function __construct(
        private readonly AttendanceDays $days,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(string $periodId): array
    {
        $period = $this->period($periodId);
        [$from, $to] = $this->cutoff($period);
        $population = $this->population($period);
        $closing = $this->closing($periodId);
        $days = DB::table('attendance_days')->whereIn('employment_id', $population)->whereBetween('work_date', [$from, $to]);
        $incidents = DB::table('attendance_incidents')->whereIn('employment_id', $population)->whereBetween('work_date', [$from, $to])
            ->where('status', 'open')->selectRaw('kind, count(*) as total')->groupBy('kind')->orderBy('kind')->get();

        return [
            'payroll_period_id' => $periodId,
            'from' => $from,
            'to' => $to,
            'status' => $closing === null ? 'open' : (string) $closing->status,
            'closed_at' => $closing?->closed_at === null ? null : CarbonImmutable::parse($closing->closed_at)->toIso8601String(),
            'reopened_at' => $closing?->reopened_at === null ? null : CarbonImmutable::parse($closing->reopened_at)->toIso8601String(),
            'reopen_reason' => $closing?->reopen_reason,
            'employments' => count($population),
            'days_calculated' => (clone $days)->count(),
            'absences' => (clone $days)->where('status', 'absent')->count(),
            'incomplete' => (clone $days)->where('status', 'incomplete')->count(),
            'late_minutes' => (int) (clone $days)->sum('late_minutes'),
            'overtime_minutes' => (int) (clone $days)->sum('overtime_minutes'),
            'open_incidents' => $incidents->mapWithKeys(fn ($r): array => [(string) $r->kind => (int) $r->total])->all(),
            'payroll_period_status' => (string) $period->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function close(string $periodId, ?string $userId): array
    {
        $period = $this->period($periodId);
        $current = $this->closing($periodId);
        if ($current !== null && $current->status === 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.periods.already_closed'));
        }
        [$from, $to] = $this->cutoff($period);
        $population = $this->population($period);
        foreach ($population as $employmentId) {
            $this->days->calculateRange($employmentId, $from, $to);
        }

        DB::transaction(function () use ($period, $periodId, $from, $to, $population, $userId): void {
            $open = DB::table('attendance_incidents')->whereIn('employment_id', $population)->whereBetween('work_date', [$from, $to])->where('status', 'open')->count();
            $closing = AttendancePeriodClosing::query()->create([
                'payroll_period_id' => $periodId, 'period_from' => $from, 'period_to' => $to, 'status' => 'closed',
                'closed_by_user_id' => $userId, 'closed_at' => now(), 'open_incidents' => $open,
            ]);
            $locked = AttendanceDay::query()->whereIn('employment_id', $population)->whereBetween('work_date', [$from, $to])
                ->update(['is_locked' => true, 'period_closing_id' => $closing->id, 'payroll_period_id' => $periodId]);
            $closing->fill(['days_locked' => $locked])->save();
            $this->audit->record('attendance.period.closed', 'attendance_period_closing', (string) $closing->id, null,
                ['payroll_period_id' => $periodId, 'from' => $from, 'to' => $to, 'days_locked' => $locked, 'open_incidents' => $open]);
            $this->outbox->record(DomainEventTypes::ATTENDANCE_PERIOD_CLOSED, 'payroll_period', $periodId, [
                'period_id' => $periodId, 'cutoff_date' => $to, 'from' => $from, 'legal_entity_id' => $period->legal_entity_id ?? null,
            ]);
        });

        return $this->summary($periodId);
    }

    /**
     * @return array<string, mixed>
     */
    public function reopen(string $periodId, string $reason, ?string $userId): array
    {
        $period = $this->period($periodId);
        $closing = $this->closing($periodId);
        if ($closing === null || $closing->status !== 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.periods.not_closed'));
        }
        if (! in_array((string) $period->status, self::PAYROLL_OPEN, true)) {
            throw new AyniException('payroll_period_closed', 409, (string) trans('attendance.periods.payroll_closed'));
        }
        DB::transaction(function () use ($closing, $periodId, $reason, $userId): void {
            AttendanceDay::query()->where('period_closing_id', $closing->id)->update(['is_locked' => false]);
            $closing->fill(['status' => 'reopened', 'reopened_by_user_id' => $userId, 'reopened_at' => now(), 'reopen_reason' => $reason])->save();
            $this->audit->record('attendance.period.reopened', 'attendance_period_closing', (string) $closing->id, ['status' => 'closed'], ['status' => 'reopened'], $reason);
            $this->outbox->record(DomainEventTypes::ATTENDANCE_PERIOD_REOPENED, 'payroll_period', $periodId, ['period_id' => $periodId, 'reason' => $reason]);
        });

        return $this->summary($periodId);
    }

    /** ¿La fecha del trabajador está en un periodo de asistencia cerrado? (RN-ASI-13) */
    public function isLocked(string $employmentId, string $date): bool
    {
        return DB::table('attendance_days')->where('employment_id', $employmentId)->where('work_date', $date)->where('is_locked', true)->exists();
    }

    public function assertOpen(string $employmentId, string $date): void
    {
        if ($this->isLocked($employmentId, $date)) {
            throw new AyniException('attendance_period_closed', 409, (string) trans('attendance.periods.locked'));
        }
    }

    private function period(string $periodId): \stdClass
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $periodId) === 1, 404);
        $row = DB::table('payroll_periods')->where('id', $periodId)->first();
        abort_unless($row instanceof \stdClass, 404);

        return $row;
    }

    private function closing(string $periodId): ?AttendancePeriodClosing
    {
        /** @var AttendancePeriodClosing|null */
        return AttendancePeriodClosing::query()->where('payroll_period_id', $periodId)->orderByDesc('closed_at')->orderByDesc('id')->first();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function cutoff(\stdClass $period): array
    {
        $from = substr((string) ($period->attendance_from ?? $period->starts_on), 0, 10);
        $to = substr((string) ($period->attendance_to ?? $period->ends_on), 0, 10);

        return [$from, $to];
    }

    /**
     * Relaciones del grupo de planilla del periodo (las mismas que toma la planilla, PER-1).
     *
     * @return list<string>
     */
    private function population(\stdClass $period): array
    {
        $from = substr((string) $period->starts_on, 0, 10);
        $to = substr((string) $period->ends_on, 0, 10);
        $group = DB::table('payroll_groups')->where('id', $period->payroll_group_id)->first(['id', 'legal_entity_id']);
        if ($group === null) {
            return [];
        }
        $query = DB::table('employments')->whereNull('employments.deleted_at')->whereNotIn('employments.status', ['cancelled', 'pending'])
            ->where('employments.hire_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('employments.termination_date')->orWhere('employments.termination_date', '>=', $from));
        $overlap = fn ($q) => $q->where('m.valid_from', '<=', $to)->where(fn ($w) => $w->whereNull('m.valid_to')->orWhere('m.valid_to', '>=', $from));
        if (DB::table('payroll_group_members')->where('payroll_group_id', $group->id)->exists()) {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('payroll_group_members as m')
                ->whereColumn('m.employment_id', 'employments.id')->where('m.payroll_group_id', $group->id)->where($overlap));
        } else {
            $query->where('employments.legal_entity_id', $group->legal_entity_id)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payroll_group_members as m')
                    ->whereColumn('m.employment_id', 'employments.id')->where('m.payroll_group_id', '<>', $group->id)->where($overlap));
        }

        return array_values($query->orderBy('employments.id')->pluck('employments.id')->map(fn ($id): string => (string) $id)->all());
    }
}
