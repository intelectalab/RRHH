<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCrew;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Cuadrilla activa con su supervisor.
 *
 * @extends Factory<AttendanceCrew>
 */
class AttendanceCrewFactory extends Factory
{
    protected $model = AttendanceCrew::class;

    public function definition(): array
    {
        return [
            'name' => 'Cuadrilla '.Str::random(5),
            'supervisor_employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'status' => 'active',
        ];
    }
}
