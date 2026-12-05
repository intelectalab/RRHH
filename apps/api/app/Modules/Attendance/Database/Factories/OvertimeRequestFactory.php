<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRequest;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Solicitud de horas extra pendiente de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<OvertimeRequest>
 */
class OvertimeRequestFactory extends Factory
{
    protected $model = OvertimeRequest::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'work_date' => '2026-03-02',
            'planned_minutes' => 60,
            'reason' => 'Cierre de mes',
            'requested_by_user_id' => fn (): string => (string) User::factory()->create()->id,
            'status' => 'pending',
            'compensation' => 'pay',
        ];
    }
}
