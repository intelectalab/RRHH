<?php

namespace App\Modules\Communications\Database\Factories;

use App\Modules\Communications\Infrastructure\Models\Announcement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CIN-1 · Publicación de comunicación interna (tabla posts).
 *
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    protected $model = Announcement::class;

    public function definition(): array
    {
        return [
            'kind' => 'news',
            'title' => 'Publicación '.Str::random(6),
            'status' => 'draft',
        ];
    }
}
