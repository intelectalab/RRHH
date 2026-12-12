<?php

namespace App\Modules\Expenses\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Expenses\Infrastructure\Models\TravelAdvance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tabla expense_advances.
 *
 * @extends Factory<TravelAdvance>
 */
class TravelAdvanceFactory extends Factory
{
    protected $model = TravelAdvance::class;

    public function definition(): array
    {
        return ['employment_id' => fn (): string => AbsenceRequestFactory::employment(), 'amount' => '300.00', 'currency' => 'PEN', 'status' => 'requested'];
    }
}
