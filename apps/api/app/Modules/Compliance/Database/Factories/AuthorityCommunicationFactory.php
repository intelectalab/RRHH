<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Database\Factories\ComplianceObligationFactory;
use App\Modules\Compliance\Infrastructure\Models\AuthorityCommunication;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Comunicación a la autoridad (sin rutas propias en este corte) (tabla authority_communications).
 *
 * @extends Factory<AuthorityCommunication>
 */
class AuthorityCommunicationFactory extends Factory
{
    protected $model = AuthorityCommunication::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => ComplianceObligationFactory::entity(),
            'authority' => 'sunafil',
            'subject_type' => 'mailbox_notice',
            'subject_id' => (string) Str::uuid(),
            'kind' => 'requirement_response',
            'status' => 'pending',
        ];
    }
}
