<?php

namespace App\Modules\Recognitions\Database\Factories;

use App\Modules\Identity\Database\Factories\UserFactory;
use App\Modules\Recognitions\Infrastructure\Models\Recognition;
use App\Modules\Recognitions\Infrastructure\Models\RecognitionComment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * REC-3 · Comentario del muro (tabla recognition_comments).
 *
 * @extends Factory<RecognitionComment>
 */
class RecognitionCommentFactory extends Factory
{
    protected $model = RecognitionComment::class;

    public function definition(): array
    {
        return [
            'recognition_id' => fn (): string => (string) Recognition::factory()->createOne()->getKey(),
            'user_id' => fn (): string => (string) UserFactory::new()->createOne()->getKey(),
            'body' => 'Bien merecido',
        ];
    }
}
