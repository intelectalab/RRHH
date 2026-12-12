<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\ProcessingPurpose;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * PRI-1 · PRI-3 · Finalidad de tratamiento.
 *
 * @extends Factory<ProcessingPurpose>
 */
class ProcessingPurposeFactory extends Factory
{
    protected $model = ProcessingPurpose::class;

    public function definition(): array
    {
        return ['code' => 'fin_'.strtolower(Str::random(8)), 'name' => 'Finalidad '.Str::random(5), 'legal_basis' => 'consent', 'requires_consent' => true];
    }
}
