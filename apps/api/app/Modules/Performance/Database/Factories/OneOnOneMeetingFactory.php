<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\OneOnOneMeeting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OneOnOneMeeting>
 */
class OneOnOneMeetingFactory extends Factory
{
    protected $model = OneOnOneMeeting::class;

    public function definition(): array
    {
        return [
            'one_on_one_series_id' => fn (): string => (string) OneOnOneSeriesFactory::new()->createOne()->getKey(),
            'scheduled_at' => '2027-01-10 15:00:00',
            'status' => 'scheduled',
        ];
    }
}
