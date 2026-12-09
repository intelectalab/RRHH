<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Performance\Infrastructure\Models\OneOnOneItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OneOnOneItem>
 */
class OneOnOneItemFactory extends Factory
{
    protected $model = OneOnOneItem::class;

    public function definition(): array
    {
        return [
            'one_on_one_meeting_id' => fn (): string => (string) OneOnOneMeetingFactory::new()->createOne()->getKey(),
            'kind' => 'commitment',
            'author_user_id' => fn (): string => (string) User::factory()->create()->getKey(),
            'content' => 'Compromiso de prueba',
            'status' => 'open',
        ];
    }
}
