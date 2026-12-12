<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Compliance\Database\Factories\ComplianceObligationFactory;
use App\Modules\Privacy\Infrastructure\Models\DataBank;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * PRI-3 · Banco de datos personales.
 *
 * @extends Factory<DataBank>
 */
class DataBankFactory extends Factory
{
    protected $model = DataBank::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => ComplianceObligationFactory::entity(), 'name' => 'Banco '.Str::random(6), 'status' => 'draft'];
    }
}
