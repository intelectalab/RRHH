<?php

namespace App\Modules\Timesheets\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Timesheets\Infrastructure\Models\Timesheet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Hoja de tiempo abierta de la semana del lunes 2 de marzo de 2026 de una relación laboral nueva.
 *
 * @extends Factory<Timesheet>
 */
class TimesheetFactory extends Factory
{
    protected $model = Timesheet::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'period_start' => '2026-03-02',
            'period_end' => '2026-03-08',
            'status' => 'open',
            'total_hours' => '0',
        ];
    }
}
