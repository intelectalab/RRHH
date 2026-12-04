<?php

namespace App\Modules\Scheduling\Database\Factories;

use App\Modules\Scheduling\Infrastructure\Models\TimePolicy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Política de tiempo de un nivel organizacional sin uso, vigente desde 2026.
 *
 * @extends Factory<TimePolicy>
 */
class TimePolicyFactory extends Factory
{
    protected $model = TimePolicy::class;

    public function definition(): array
    {
        return [
            'name' => 'Política '.Str::random(6),
            'tolerance_minutes' => 5,
            'valid_from' => '2026-01-01',
        ];
    }
}
