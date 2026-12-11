<?php

namespace App\Modules\Unions\Database\Factories;

use App\Modules\Compliance\Database\Factories\ComplianceObligationFactory;
use App\Modules\Unions\Infrastructure\Models\Union;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SIN-1 · Sindicato de una empresa (tabla unions).
 *
 * @extends Factory<Union>
 */
class UnionFactory extends Factory
{
    protected $model = Union::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => ComplianceObligationFactory::entity(),
            'name' => 'Sindicato '.Str::random(6),
            'kind' => 'company',
            'dues_calculation' => 'fixed',
            'dues_amount' => '20.00',
            'currency' => 'PEN',
            'status' => 'active',
        ];
    }
}
