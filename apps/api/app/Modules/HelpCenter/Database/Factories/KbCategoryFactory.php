<?php

namespace App\Modules\HelpCenter\Database\Factories;

use App\Modules\HelpCenter\Infrastructure\Models\KbCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<KbCategory>
 */
class KbCategoryFactory extends Factory
{
    protected $model = KbCategory::class;

    public function definition(): array
    {
        return ['name' => 'Categoría '.Str::random(8), 'sort_order' => 10, 'status' => 'active'];
    }
}
