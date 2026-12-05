<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCorrectionRequest;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Regularización pendiente de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<AttendanceCorrectionRequest>
 */
class AttendanceCorrectionRequestFactory extends Factory
{
    protected $model = AttendanceCorrectionRequest::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'work_date' => '2026-03-02',
            'requested_by_user_id' => fn (): string => (string) User::factory()->create()->id,
            'kind' => 'missing_punch',
            'proposed_punched_at' => '2026-03-02 22:00:00+00',
            'proposed_kind' => 'out',
            'reason' => 'Olvidé marcar',
            'status' => 'pending',
        ];
    }
}
