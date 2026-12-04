<?php

namespace App\Modules\Scheduling\Database\Factories;

use App\Modules\Scheduling\Infrastructure\Models\ShiftPattern;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Patrón de dos días de descanso (sin turnos del catálogo).
 *
 * @extends Factory<ShiftPattern>
 */
class ShiftPatternFactory extends Factory
{
    protected $model = ShiftPattern::class;

    public function definition(): array
    {
        return [
            'code' => 'P'.Str::upper(Str::random(8)),
            'name' => 'Patrón '.Str::random(6),
            'cycle_length' => 2,
            'pattern' => [['shift_id' => null], ['shift_id' => null]],
            'status' => 'active',
        ];
    }
}
