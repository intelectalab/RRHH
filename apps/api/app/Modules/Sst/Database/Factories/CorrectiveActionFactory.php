<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\CorrectiveAction;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-4 · Medida correctiva o preventiva (tabla corrective_actions).
 *
 * @extends Factory<CorrectiveAction>
 */
class CorrectiveActionFactory extends Factory
{
    protected $model = CorrectiveAction::class;

    public function definition(): array
    {
        return ['source_type' => 'other', 'source_id' => (string) Str::uuid(), 'description' => 'Medida '.Str::random(6), 'due_on' => LocalDate::today()->addWeek()->toDateString(), 'status' => 'open'];
    }
}
