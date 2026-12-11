<?php

namespace App\Modules\Assets\Database\Factories;

use App\Modules\Assets\Infrastructure\Models\AssetCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tabla asset_categories.
 *
 * @extends Factory<AssetCategory>
 */
class AssetCategoryFactory extends Factory
{
    protected $model = AssetCategory::class;

    public function definition(): array
    {
        return ['code' => 'CAT-'.Str::upper(Str::random(6)), 'name' => 'Equipos '.Str::random(4), 'kind' => 'equipment'];
    }
}
