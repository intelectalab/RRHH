<?php

namespace App\Modules\Helpdesk\Database\Factories;

use App\Modules\Helpdesk\Infrastructure\Models\TicketResponseTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TicketResponseTemplate>
 */
class TicketResponseTemplateFactory extends Factory
{
    protected $model = TicketResponseTemplate::class;

    public function definition(): array
    {
        return ['name' => 'Respuesta '.Str::random(8), 'body' => 'Hola, gracias por escribirnos.', 'status' => 'active'];
    }
}
