<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendanceCrew;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCrewMember;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ASI-5 · Integrantes de una cuadrilla con vigencia (regla 2): una persona está en una sola cuadrilla a la vez.
 * Asignarla a otra cierra la fila vigente el día anterior e inserta otra; terminar es fijar valid_to. Nada se
 * borra: la base impide solapes (restricción de exclusión) y la historia queda para la marcación de fechas pasadas.
 */
final class CrewRoster
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function assign(AttendanceCrew $crew, string $employmentId, string $validFrom): AttendanceCrewMember
    {
        if (! DB::table('employments')->where('id', $employmentId)->whereIn('status', EmploymentClock::PUNCHABLE)->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.crews.employment_unknown'));
        }
        if (AttendanceCrewMember::query()->where('employment_id', $employmentId)->where('valid_from', '>=', $validFrom)->exists()) {
            throw new AyniException('conflict', 409, (string) trans('attendance.crews.member_overlap'));
        }

        return DB::transaction(function () use ($crew, $employmentId, $validFrom): AttendanceCrewMember {
            $current = AttendanceCrewMember::query()->where('employment_id', $employmentId)->where('valid_from', '<', $validFrom)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $validFrom))->first();
            if ($current instanceof AttendanceCrewMember) {
                $before = ['attendance_crew_id' => $current->attendance_crew_id, 'valid_to' => $current->valid_to];
                $current->valid_to = CarbonImmutable::parse($validFrom)->subDay()->toDateString();
                $current->save();
                $this->audit->record('attendance.crew_member.ended', 'attendance_crew_member', (string) $current->id, $before,
                    ['attendance_crew_id' => $current->attendance_crew_id, 'valid_to' => $current->valid_to]);
            }
            $member = new AttendanceCrewMember;
            $member->fill(['attendance_crew_id' => $crew->id, 'employment_id' => $employmentId, 'valid_from' => $validFrom])->save();
            $this->audit->record('attendance.crew_member.assigned', 'attendance_crew_member', (string) $member->id, null,
                ['attendance_crew_id' => $crew->id, 'employment_id' => $employmentId, 'valid_from' => $validFrom]);

            return $member->refresh();
        });
    }

    public function end(AttendanceCrewMember $member, string $validTo): AttendanceCrewMember
    {
        if ($member->valid_to !== null && (string) $member->valid_to <= $validTo) {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.crews.member_ended'));
        }
        if ($validTo < (string) $member->valid_from) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.crews.end_before_start'));
        }
        $before = ['valid_to' => $member->valid_to];
        $member->valid_to = $validTo;
        $member->save();
        $this->audit->record('attendance.crew_member.ended', 'attendance_crew_member', (string) $member->id, $before, ['valid_to' => $validTo]);

        return $member->refresh();
    }

    /**
     * Integrantes vigentes en una fecha.
     *
     * @return list<string> relaciones laborales
     */
    public function membersOn(AttendanceCrew $crew, string $date): array
    {
        return array_values(AttendanceCrewMember::query()->where('attendance_crew_id', $crew->id)->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
            ->pluck('employment_id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * Filas de integrantes (vigentes y pasadas) con su nombre, para el detalle de la cuadrilla.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(AttendanceCrew $crew, string $today): array
    {
        $rows = DB::table('attendance_crew_members as m')->join('employments as e', 'e.id', '=', 'm.employment_id')
            ->join('people as p', 'p.id', '=', 'e.person_id')->where('m.attendance_crew_id', $crew->id)
            ->orderByDesc('m.valid_from')->get(['m.id', 'm.employment_id', 'm.valid_from', 'm.valid_to', 'e.employee_code', 'p.first_names', 'p.paternal_surname']);

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id,
            'employment_id' => (string) $r->employment_id,
            'employee_code' => $r->employee_code,
            'employee_name' => trim($r->first_names.' '.$r->paternal_surname),
            'valid_from' => (string) $r->valid_from,
            'valid_to' => $r->valid_to === null ? null : (string) $r->valid_to,
            'current' => (string) $r->valid_from <= $today && ($r->valid_to === null || (string) $r->valid_to >= $today),
        ])->all());
    }
}
