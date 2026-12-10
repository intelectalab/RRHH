<?php

namespace App\Modules\Recognitions\Database\Factories;

use App\Modules\Recognitions\Infrastructure\Models\CompanyValue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * REC-1 · Valor de la empresa (tabla company_values).
 *
 * @extends Factory<CompanyValue>
 */
class CompanyValueFactory extends Factory
{
    protected $model = CompanyValue::class;

    public function definition(): array
    {
        return [
            'name' => 'Valor '.Str::random(5),
            'status' => 'active',
        ];
    }
}
