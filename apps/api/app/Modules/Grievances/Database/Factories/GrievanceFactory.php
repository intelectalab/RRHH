<?php

namespace App\Modules\Grievances\Database\Factories;

use App\Modules\Grievances\Application\TrackingCodes;
use App\Modules\Grievances\Infrastructure\Models\ComplaintChannel;
use App\Modules\Grievances\Infrastructure\Models\Grievance;
use App\Shared\Security\FieldCipher;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Grievance>
 */
class GrievanceFactory extends Factory
{
    protected $model = Grievance::class;

    public function definition(): array
    {
        return [
            'complaint_channel_id' => fn (): string => (string) ComplaintChannel::factory()->createOne()->getKey(),
            'tracking_code_hash' => TrackingCodes::hash(TrackingCodes::generate()),
            'access_secret_hash' => password_hash('clave-segura', PASSWORD_DEFAULT),
            'is_anonymous' => true,
            'category' => 'ethics',
            'description_enc' => FieldCipher::encrypt('Relato de prueba'),
            'status' => 'received',
            'received_on' => LocalDate::string(),
        ];
    }
}
