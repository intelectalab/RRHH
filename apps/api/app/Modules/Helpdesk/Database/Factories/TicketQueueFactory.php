<?php

namespace App\Modules\Helpdesk\Database\Factories;

use App\Modules\Helpdesk\Infrastructure\Models\TicketQueue;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TicketQueue>
 */
class TicketQueueFactory extends Factory
{
    protected $model = TicketQueue::class;

    public function definition(): array
    {
        return ['name' => 'Cola '.Str::random(8), 'assignment_mode' => 'manual', 'status' => 'active'];
    }
}
