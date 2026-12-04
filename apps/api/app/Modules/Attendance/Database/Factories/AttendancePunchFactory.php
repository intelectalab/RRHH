<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Marca de entrada web de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<AttendancePunch>
 */
class AttendancePunchFactory extends Factory
{
    protected $model = AttendancePunch::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'punched_at' => '2026-03-02 13:00:00+00',
            'kind' => 'in',
            'method' => 'web',
            'entry_type' => 'original',
            'client_id' => 'f-'.Str::uuid(),
        ];
    }
}
