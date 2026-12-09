<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\TalentPool;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TalentPool>
 */
class TalentPoolFactory extends Factory
{
    protected $model = TalentPool::class;

    public function definition(): array
    {
        return [
            'name' => 'Grupo '.Str::random(6),
            'is_dynamic' => false,
        ];
    }
}
