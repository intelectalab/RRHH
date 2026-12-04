<?php

namespace App\Modules\Scheduling\Database\Factories;

use App\Modules\Scheduling\Infrastructure\Models\ShiftAssignment;
use App\Modules\Scheduling\Infrastructure\Models\ShiftSwapRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Intercambio pendiente entre dos turnos publicados del mismo día de dos relaciones laborales nuevas.
 *
 * @extends Factory<ShiftSwapRequest>
 */
class ShiftSwapRequestFactory extends Factory
{
    protected $model = ShiftSwapRequest::class;

    public function definition(): array
    {
        return [
            'requester_assignment_id' => fn (): string => (string) ShiftAssignment::factory()->create(['status' => 'published'])->id,
            'requester_employment_id' => fn (array $a): string => (string) ShiftAssignment::query()->whereKey($a['requester_assignment_id'])->value('employment_id'),
            'counterpart_assignment_id' => fn (): string => (string) ShiftAssignment::factory()->create(['status' => 'published'])->id,
            'counterpart_employment_id' => fn (array $a): string => (string) ShiftAssignment::query()->whereKey($a['counterpart_assignment_id'])->value('employment_id'),
            'status' => 'pending',
        ];
    }
}
