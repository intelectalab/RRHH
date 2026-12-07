<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\TimeBankMovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Ajuste positivo en la bolsa de horas de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<TimeBankMovement>
 */
class TimeBankMovementFactory extends Factory
{
    protected $model = TimeBankMovement::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'entry_type' => 'adjustment',
            'minutes' => 60,
            'effective_on' => '2026-03-02',
            'reason' => 'Saldo inicial',
        ];
    }
}
