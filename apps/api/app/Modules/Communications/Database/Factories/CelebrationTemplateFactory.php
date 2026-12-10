<?php

namespace App\Modules\Communications\Database\Factories;

use App\Modules\Communications\Infrastructure\Models\CelebrationTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CIN-4 · Plantilla de las publicaciones automáticas de cumpleaños y aniversarios (tabla celebration_templates).
 * Hay una plantilla activa por tipo: la fábrica retira la activa del mismo tipo antes de crear otra.
 *
 * @extends Factory<CelebrationTemplate>
 */
class CelebrationTemplateFactory extends Factory
{
    protected $model = CelebrationTemplate::class;

    public function definition(): array
    {
        return [
            'kind' => 'birthday',
            'title_template' => 'Feliz cumpleaños, {nombre} '.Str::random(4),
            'body_template' => 'Hoy celebramos a {nombre}.',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (CelebrationTemplate $template): void {
            CelebrationTemplate::query()->where('kind', $template->getAttribute('kind'))->delete();
        });
    }
}
