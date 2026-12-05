<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Día calculado de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<AttendanceDay>
 */
class AttendanceDayFactory extends Factory
{
    protected $model = AttendanceDay::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'work_date' => '2026-03-02',
            'status' => 'complete',
            'worked_minutes' => 480,
        ];
    }
}
