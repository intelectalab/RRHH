<?php

namespace App\Modules\Careers\Database\Factories;

use App\Modules\Careers\Infrastructure\Models\TalentReview;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CAR-7 · Sesión de revisión de talento (tabla talent_reviews).
 *
 * @extends Factory<TalentReview>
 */
class TalentReviewFactory extends Factory
{
    protected $model = TalentReview::class;

    public function definition(): array
    {
        return [
            'name' => 'Sesión '.Str::random(6),
            'status' => 'draft',
        ];
    }
}
