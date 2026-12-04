<?php

namespace App\Modules\Scheduling\Database\Factories;

use App\Modules\Scheduling\Infrastructure\Models\Shift;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Turno de mañana común a todas las sedes.
 *
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    public function definition(): array
    {
        return [
            'code' => 'T'.Str::upper(Str::random(8)),
            'name' => 'Turno '.Str::random(6),
            'kind' => 'morning',
            'start_time' => '08:00',
            'end_time' => '16:00',
            'break_minutes' => 60,
            'status' => 'active',
        ];
    }
}
