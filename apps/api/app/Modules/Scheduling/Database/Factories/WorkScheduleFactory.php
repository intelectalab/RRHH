<?php

namespace App\Modules\Scheduling\Database\Factories;

use App\Modules\Scheduling\Infrastructure\Models\WorkSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Horario fijo de lunes a viernes sin días configurados (los días se agregan en cada prueba).
 *
 * @extends Factory<WorkSchedule>
 */
class WorkScheduleFactory extends Factory
{
    protected $model = WorkSchedule::class;

    public function definition(): array
    {
        return [
            'code' => 'H'.Str::upper(Str::random(8)),
            'name' => 'Horario '.Str::random(6),
            'kind' => 'fixed',
            'weekly_hours' => '40',
            'status' => 'active',
        ];
    }
}
