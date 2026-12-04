<?php

namespace App\Modules\Ai\Infrastructure;

use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Ai\PublicContentAnswerer;

/**
 * WEB-10 · Responde con el mismo proveedor de IA de la aplicación (IAR-1) a partir de fuentes públicas. No registra en
 * la bitácora de IA de las organizaciones (exige organización): el consumo queda en quien llama.
 */
final class PublicContentAnswererAdapter implements PublicContentAnswerer
{
    public function __construct(private readonly AiProvider $provider) {}

    public function answer(string $useCase, string $question, string $locale, array $sources): array
    {
        $c = $this->provider->answer(new AiPrompt($useCase, $question, $locale, $sources));

        return [
            'text' => $c->text, 'explanation' => $c->explanation, 'citations' => $c->citations,
            'input_tokens' => $c->inputTokens, 'output_tokens' => $c->outputTokens, 'model' => $c->model,
        ];
    }
}
