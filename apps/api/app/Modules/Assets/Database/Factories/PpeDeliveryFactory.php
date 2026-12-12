<?php

namespace App\Modules\Assets\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Assets\Infrastructure\Models\PpeDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tabla ppe_deliveries.
 *
 * @extends Factory<PpeDelivery>
 */
class PpeDeliveryFactory extends Factory
{
    protected $model = PpeDelivery::class;

    public function definition(): array
    {
        return ['employment_id' => fn (): string => AbsenceRequestFactory::employment(), 'delivered_on' => now()->toDateString(), 'status' => 'delivered'];
    }
}
