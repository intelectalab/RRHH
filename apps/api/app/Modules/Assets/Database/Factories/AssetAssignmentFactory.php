<?php

namespace App\Modules\Assets\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Assets\Infrastructure\Models\Asset;
use App\Modules\Assets\Infrastructure\Models\AssetAssignment;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tabla asset_assignments.
 *
 * @extends Factory<AssetAssignment>
 */
class AssetAssignmentFactory extends Factory
{
    protected $model = AssetAssignment::class;

    public function definition(): array
    {
        return ['asset_id' => fn (): string => (string) Asset::factory()->create(['status' => 'assigned'])->id, 'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'assigned_on' => LocalDate::string(), 'status' => 'active'];
    }
}
