<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Database\Factories\ComplianceObligationFactory;
use App\Modules\Compliance\Infrastructure\Models\ComplianceDeadline;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CUM-7 · Plazo legal en curso (tabla compliance_deadlines).
 *
 * @extends Factory<ComplianceDeadline>
 */
class ComplianceDeadlineFactory extends Factory
{
    protected $model = ComplianceDeadline::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => ComplianceObligationFactory::entity(),
            'subject_type' => 'mailbox_notice',
            'subject_id' => (string) Str::uuid(),
            'deadline_code' => 'mailbox_response',
            'parameter_code' => 'cumplimiento.casilla_plazo_respuesta_dias_habiles',
            'parameter_value' => '3',
            'day_kind' => 'business',
            'starts_at' => now(),
            'due_at' => now()->addDays(5),
            'status' => 'running',
        ];
    }
}
