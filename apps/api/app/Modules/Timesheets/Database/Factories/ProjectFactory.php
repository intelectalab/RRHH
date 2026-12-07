<?php

namespace App\Modules\Timesheets\Database\Factories;

use App\Modules\Timesheets\Infrastructure\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Proyecto activo.
 *
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    public function definition(): array
    {
        return [
            'code' => 'PRY-'.Str::upper(Str::random(6)),
            'name' => 'Proyecto '.Str::random(5),
            'status' => 'active',
            'is_billable' => false,
        ];
    }
}
