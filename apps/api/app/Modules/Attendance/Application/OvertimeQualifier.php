<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRecord;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRequest;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Support\Facades\DB;

/**
 * BHO-2 · Calificación del sobretiempo de un día calculado (RN-ASI-11, RN-BHO-01 a RN-BHO-08).
 *
 * El exceso sobre la jornada (o todo lo trabajado en feriado o descanso) se reparte en:
 *  - aprobado: hasta lo autorizado por solicitudes aprobadas del día (antes o después de trabajarlo); si la política
 *    no exige autorización, todo. Se pagan o acreditan las horas efectivamente trabajadas hasta el máximo aprobado
 *    y el exceso vuelve a «por calificar» (RN-BHO-08);
 *  - rechazado: lo que el jefe no reconoció (solicitud posterior rechazada);
 *  - pendiente: el resto, que se lista para que el jefe decida (BHO-1, RN-BHO-01).
 * Cada parte se divide por tramos: las primeras horas del día en el primer tramo (parámetro legal
 * sobretiempo_tramo1_horas, por validar) y el resto en el segundo (RN-BHO-02); en feriado o descanso, con la regla
 * propia de esos días (RN-BHO-07). Sin el parámetro, todo queda en el primer tramo y la explicación lo advierte.
 * Un trabajador no sujeto a control no registra horas extra (RN-BHO-06).
 */
final class OvertimeQualifier
{
    public const TIER1_HOURS = 'sobretiempo_tramo1_horas';

    public function __construct(private readonly LegalParameters $legal, private readonly TimeBank $bank) {}

    /**
     * @param  array<string, mixed>|null  $policy  overtime_requires_approval y overtime_compensation
     */
    public function sync(AttendanceDay $day, ?array $policy): void
    {
        $date = substr((string) $day->work_date, 0, 10);
        $total = (bool) $day->is_exempt ? 0 : (int) $day->overtime_minutes;
        $requests = OvertimeRequest::query()->where('employment_id', $day->employment_id)->where('work_date', $date)
            ->whereIn('status', ['approved', 'rejected'])->orderBy('created_at')->get();
        $requiresApproval = (bool) ($policy['overtime_requires_approval'] ?? true);
        $defaultCompensation = ($policy['overtime_compensation'] ?? 'pay') === 'time_bank' ? 'time_bank' : 'pay';

        $approvedCap = 0;
        $rejectedCap = 0;
        $compensation = $defaultCompensation;
        $approvedRequest = null;
        foreach ($requests as $r) {
            if ($r->status === 'approved') {
                $approvedCap += (int) $r->planned_minutes;
                $approvedRequest ??= (string) $r->id;
                $compensation = (string) $r->compensation;
            } else {
                $rejectedCap += (int) $r->planned_minutes;
            }
        }
        $approved = $requiresApproval ? min($total, $approvedCap) : $total;
        $rejected = $requiresApproval ? min($total - $approved, $rejectedCap) : 0;
        $pending = $total - $approved - $rejected;

        [$tier1Limit, $limitPending] = $this->tier1Limit($day->employment_id, $date);
        $special = (bool) $day->holiday_worked ? 'holiday' : ((bool) $day->rest_day_worked ? 'rest_day' : null);
        $desired = [];
        $used = 0;
        foreach (['approved' => $approved, 'pending' => $pending, 'rejected' => $rejected] as $status => $minutes) {
            if ($minutes <= 0) {
                continue;
            }
            if ($special !== null) {
                $desired[$special.'|'.$status] = $minutes;

                continue;
            }
            $inTier1 = $tier1Limit === null ? $minutes : max(0, min($minutes, $tier1Limit - $used));
            $used += $minutes;
            if ($inTier1 > 0) {
                $desired['tier1|'.$status] = $inTier1;
            }
            if ($minutes - $inTier1 > 0) {
                $desired['tier2|'.$status] = $minutes - $inTier1;
            }
        }

        $explanation = [
            'rule' => $special === null ? 'RN-BHO-02' : 'RN-BHO-07',
            'day_kind' => $special ?? 'workday',
            'worked_minutes' => (int) $day->worked_minutes,
            'scheduled_minutes' => (int) ($day->scheduled_minutes ?? 0),
            'overtime_minutes' => $total,
            'approved_minutes' => $approved,
            'pending_minutes' => $pending,
            'rejected_minutes' => $rejected,
            'requires_approval' => $requiresApproval,
            'approved_cap_minutes' => $requiresApproval ? $approvedCap : null,
            'tier1_limit_minutes' => $tier1Limit,
            'tier1_parameter' => self::TIER1_HOURS,
            'tier1_pending_validation' => $limitPending,
            'exempt' => (bool) $day->is_exempt,
        ];

        $existing = OvertimeRecord::query()->where('employment_id', $day->employment_id)->where('work_date', $date)->get()
            ->keyBy(fn (OvertimeRecord $r): string => $r->tier.'|'.$r->status);
        foreach ($desired as $key => $minutes) {
            [$tier, $status] = explode('|', $key);
            $row = $existing->pull($key) ?? new OvertimeRecord(['employment_id' => $day->employment_id, 'work_date' => $date, 'tier' => $tier, 'status' => $status]);
            $row->fill([
                'attendance_day_id' => $day->id,
                'minutes' => $minutes,
                'compensation' => $compensation,
                'overtime_request_id' => $status === 'approved' ? $approvedRequest : null,
                'explanation' => $explanation,
            ])->save();
        }
        // Lo que ya no corresponde (el día cambió) se retira: es un resultado del cálculo, no un registro original.
        foreach ($existing as $gone) {
            $gone->delete();
        }

        $tier1 = array_sum(array_map(fn (string $k, int $m): int => str_starts_with($k, 'tier1|') ? $m : 0, array_keys($desired), $desired));
        $tier2 = array_sum(array_map(fn (string $k, int $m): int => str_starts_with($k, 'tier2|') ? $m : 0, array_keys($desired), $desired));
        if ((int) $day->overtime_tier1_minutes !== $tier1 || (int) $day->overtime_tier2_minutes !== $tier2) {
            $day->fill(['overtime_tier1_minutes' => $tier1, 'overtime_tier2_minutes' => $tier2])->save();
        }
        // BHO-3 · Lo aprobado para compensación se acredita (o se corrige) en la bolsa de horas.
        $this->bank->syncDay((string) $day->employment_id, $date);
    }

    /**
     * Minutos del primer tramo (parámetro legal con vigencia) y si el parámetro está por validar.
     *
     * @return array{0: int|null, 1: bool}
     */
    private function tier1Limit(string $employmentId, string $date): array
    {
        $row = DB::table('employments as e')->join('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')->where('e.id', $employmentId)->first(['l.country_code']);
        if ($row === null) {
            return [null, true];
        }
        $regime = DB::table('employment_labor_regimes')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($regime, $date);
        $code = $regime->value('labor_regime_code');
        $p = $this->legal->at((string) $row->country_code, self::TIER1_HOURS, $date, $code === null ? null : (string) $code);
        if ($p === null || ! is_numeric($p['value'])) {
            return [null, true];
        }

        return [(int) round((float) $p['value'] * 60), $p['pending_validation']];
    }
}
