<?php

namespace App\Modules\Grievances\Database\Factories;

use App\Modules\Grievances\Infrastructure\Models\DisciplinaryFaultType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DisciplinaryFaultType>
 */
class DisciplinaryFaultTypeFactory extends Factory
{
    protected $model = DisciplinaryFaultType::class;

    public function definition(): array
    {
        return ['code' => 'F-'.Str::upper(Str::random(5)), 'name' => 'Falta '.Str::random(5), 'severity' => 'minor', 'internal_rule_reference' => 'RIT art. 20', 'is_active' => true];
    }
}
