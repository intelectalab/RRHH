<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Compensation\Infrastructure\Models\CompensationCycle;
use App\Modules\Organization\Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CompensationCycle>
 */
class CompensationCycleFactory extends Factory
{
    protected $model = CompensationCycle::class;

    public function definition(): array
    {
        return [
            'name' => 'Revisión '.Str::random(5),
            'fiscal_year' => 2026,
            'legal_entity_id' => fn (): string => LegalEntityFactory::new()->createOne()->getKey(),
            'effective_on' => '2026-04-01',
            'budget_amount' => '10000.00',
            'currency' => 'PEN',
            'status' => 'draft',
        ];
    }
}
