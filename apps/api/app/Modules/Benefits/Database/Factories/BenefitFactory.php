<?php

namespace App\Modules\Benefits\Database\Factories;

use App\Modules\Benefits\Infrastructure\Models\Benefit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * BNF-1 · Beneficio del catálogo (tabla benefits).
 *
 * @extends Factory<Benefit>
 */
class BenefitFactory extends Factory
{
    protected $model = Benefit::class;

    public function definition(): array
    {
        return [
            'code' => 'BNF-'.Str::upper(Str::random(6)),
            'name' => 'Beneficio '.Str::random(6),
            'category' => 'wellness',
            'status' => 'active',
        ];
    }
}
